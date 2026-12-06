<?php

namespace App\Content\Generation;

use App\Catalogue\CatalogueSnapshot;
use App\Catalogue\FactIndex;
use App\Catalogue\Fetch\Competitions;
use App\Catalogue\JsonLines;
use App\Catalogue\OpenfootballFacts;
use App\Catalogue\Reconciler;
use App\Catalogue\Season;
use App\Enums\CompetitionType;
use App\Support\TextNormalizer;
use Carbon\CarbonImmutable;
use Closure;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Quickfire questions generated from the catalogue snapshot and the content pack, from `confirmed` facts only
 * (App\Catalogue\Reconciler): penalty shootouts of the World Cup and the Euro and edition winners, and nothing else:
 * Quickfire is trivia, so no match score, scorer or team list is asked. Every option is of the answer's kind and is
 * wrong by the snapshot.
 *
 * Nothing is random and nothing reads the clock: the choice among wrong options and the order of the options follow
 * sha1 of the item's key, and keys are built from QIDs and dates, so the same snapshot and pack give the same items
 * and a changed fact changes only its own item. No network request is made and no database is read.
 *
 * A candidate is skipped, and counted, when its round has no wording (`round`), a name it needs is missing
 * (`no_name`), fewer than three wrong options exist (`distractors`), the question is longer than 255 characters
 * (`too_long`) or the question is asked already, by a hand-written one or a lower key (`duplicate`). A winner question
 * is also skipped when a hand-written question tagged with the same edition has the same answer (`hand_written`); a
 * shootout question with the same answer is another question.
 *
 * @phpstan-import-type Fact from Reconciler
 * @phpstan-import-type LeagueTable from OpenfootballFacts
 *
 * @phpstan-type Item array{key: string, context: null, question: string, options: list<string>, answer: string, facts_as_of: null, difficulty: int, tags: list<string>, sources: list<array{url: string, note: string}>}
 */
final class QuickfireGenerator
{
    public const array FAMILIES = ['winner', 'shootout'];

    public const array SKIPS = ['distractors', 'no_name', 'round', 'too_long', 'hand_written', 'duplicate'];

    private const int WRONG_OPTIONS = 3;

    private const int QUESTION_MAX = 255;

    /** The lowest table position a wrong option of a league winner is taken from (positions 2 to 4, up to 6 on ties). */
    private const int LAST_TABLE_POSITION = 6;

    /** @var array<string, string> names of the content pack's entities by QID */
    private array $packNames = [];

    /** @var array<string, array<string, true>> edition QID => norm() of the answers of the hand-written items tagged with it */
    private array $handAnswers = [];

    /** @var array<string, true> norm() of the hand-written questions */
    private array $handQuestions = [];

    /** @var array<string, array{name: string, type: CompetitionType}> by QID */
    private array $competitions = [];

    /** @var list<array<string, mixed>> editions.jsonl */
    private array $editions = [];

    /** @var array<string, array<string, mixed>> the edition line by "competition QID|season" */
    private array $editionOf = [];

    /** @var array<string, string> club names by QID */
    private array $clubs = [];

    /** @var array<string, string|null> nation QID of each national team, by its QID */
    private array $nationalTeams = [];

    /** @var array<string, string> nation names by QID */
    private array $nations = [];

    /** @var array<string, list<array<string, mixed>>> martj42 team names by team QID */
    private array $teamNames = [];

    /** @var array<string, int> Wikidata sitelinks by QID */
    private array $sitelinks = [];

    /** @var array<string, array<string, array{string, string}>> OpenfootballFacts::editionTeams() */
    private array $openfootballTeams = [];

    /** @var array<string, array<string, mixed>> the international openfootball match rows by ref */
    private array $matches = [];

    /** @var list<Fact> */
    private array $confirmedShootouts = [];

    /** @var list<Item> */
    private array $items = [];

    /** @var array<string, int> */
    private array $skipped = [];

    public function __construct(private readonly Reconciler $reconciler = new Reconciler) {}

    /**
     * The wording of an openfootball round of the World Cup or the Euro, null for one without any.
     */
    public static function roundPhrase(?string $round): ?string
    {
        if ($round === null) {
            return null;
        }

        return match (true) {
            $round === 'Final' => 'final',
            $round === 'Final, Replay' => 'final replay',
            $round === 'Semi-final', $round === 'Semi-finals' => 'semi-final',
            $round === 'Quarter-final', $round === 'Quarter-finals' => 'quarter-final',
            in_array($round, ['Third place play-off', 'Match for third place', 'Play-off for third place', 'Bronze final'], true) => 'third-place match',
            $round === 'Final Round' => 'final round',
            $round === '1st Round' => 'first round',
            $round === 'Preliminary Round' => 'preliminary round',
            preg_match('/^Round of ([0-9]+)$/D', $round, $match) === 1 => "round of {$match[1]}",
            preg_match('/^(?:Group Matches, |Group Stage, |First [Ss]tage, )?Group [0-9A-Z]$/D', $round) === 1 => 'group stage',
            preg_match('/^Second Round, Group [0-9A-Z]$/D', $round) === 1 => 'second round',
            default => null,
        };
    }

    /**
     * The items of the snapshot in $catalogueDir, sorted by key, with the content pack in $packDir (entities.json for
     * the names, quickfire.json for what the hand-written questions already ask); counts has the items per family
     * ("family:<name>") and level ("level:<n>") and the skipped candidates per reason ("skipped:<reason>").
     *
     * @return array{items: list<Item>, counts: array<string, int>}
     *
     * @throws InvalidArgumentException when the snapshot has errors
     * @throws RuntimeException when a pack file cannot be read
     * @throws JsonException when a pack file is not JSON
     */
    public function generate(string $catalogueDir, string $packDir): array
    {
        $snapshot = CatalogueSnapshot::load($catalogueDir);
        if ($snapshot->errors() !== []) {
            throw new InvalidArgumentException("the catalogue snapshot in {$catalogueDir} has errors:\n".implode("\n", $snapshot->errors()));
        }

        $this->items = [];
        $this->skipped = array_fill_keys(self::SKIPS, 0);
        $this->readPack(mb_rtrim($packDir, '/'));
        $this->readSmallFiles($snapshot);

        $index = FactIndex::build($snapshot);
        $tables = OpenfootballFacts::leagueTables($index);
        $this->openfootballTeams = OpenfootballFacts::editionTeams($index, $snapshot);
        $this->readInternationals($index);

        $this->shootouts();
        $this->winners($tables, $index);

        $items = $this->distinctQuestions();

        $counts = [];
        $families = array_count_values(array_map(fn (array $item) => explode('-', $item['key'])[1], $items));
        foreach (self::FAMILIES as $family) {
            $counts["family:{$family}"] = $families[$family] ?? 0;
        }
        $levels = array_count_values(array_column($items, 'difficulty'));
        foreach ([1, 2, 3] as $level) {
            $counts["level:{$level}"] = $levels[$level] ?? 0;
        }
        foreach ($this->skipped as $reason => $count) {
            $counts["skipped:{$reason}"] = $count;
        }

        // Nothing of a run stays in memory.
        $this->items = $this->editions = $this->editionOf = $this->matches = $this->confirmedShootouts = [];
        $this->openfootballTeams = [];

        return ['items' => $items, 'counts' => $counts];
    }

    private function readPack(string $dir): void
    {
        $this->packNames = $this->handAnswers = $this->handQuestions = [];
        foreach ($this->packFile("{$dir}/entities.json") as $entity) {
            if (is_string($entity['qid'] ?? null) && is_string($entity['name'] ?? null)) {
                $this->packNames[$entity['qid']] ??= $entity['name'];
            }
        }
        foreach ($this->packFile("{$dir}/quickfire.json") as $item) {
            if (is_string($item['question'] ?? null)) {
                $this->handQuestions[TextNormalizer::norm($item['question'])] = true;
            }
            if (! is_string($item['answer'] ?? null) || ! is_array($item['tags'] ?? null)) {
                continue;
            }
            foreach ($item['tags'] as $tag) {
                if (is_string($tag)) {
                    $this->handAnswers[$tag][TextNormalizer::norm($item['answer'])] = true;
                }
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function packFile(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException("{$path}: missing.");
        }
        $items = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($items)) {
            throw new RuntimeException("{$path}: not a JSON array.");
        }

        return array_values(array_filter($items, is_array(...)));
    }

    private function readSmallFiles(CatalogueSnapshot $snapshot): void
    {
        $this->competitions = $this->editionOf = $this->clubs = $this->nationalTeams = $this->nations = $this->teamNames = $this->sitelinks = [];
        foreach ($snapshot->lines('competitions') as $line) {
            $this->competitions[$line['qid']] = ['name' => $line['name'], 'type' => CompetitionType::from($line['type'])];
        }
        $this->editions = $snapshot->lines('editions');
        foreach ($this->editions as $line) {
            $this->editionOf["{$line['competition']}|{$line['season']}"] = $line;
        }
        foreach ($snapshot->stream('clubs') as $line) {
            $this->clubs[$line['qid']] = $line['name'];
        }
        foreach ($snapshot->lines('national_teams') as $line) {
            $this->nationalTeams[$line['qid']] = $line['nation'];
        }
        foreach ($snapshot->lines('nations') as $line) {
            $this->nations[$line['qid']] = $line['name'];
        }
        foreach ($snapshot->lines('martj42/team_names') as $line) {
            $this->teamNames[$line['team']][] = $line;
        }
        // Not a file of CatalogueSnapshot: catalogue:sync neither loads nor fingerprints it. Without it no question
        // gets a popularity term.
        $sitelinks = $snapshot->path().'/sitelinks.jsonl';
        if (is_file($sitelinks)) {
            foreach (JsonLines::read($sitelinks) as $line) {
                $this->sitelinks[(string) $line['qid']] = (int) $line['sitelinks'];
            }
        }
    }

    /** Reconciles the internationals year by year and keeps their openfootball matches and the confirmed shootouts. */
    private function readInternationals(FactIndex $index): void
    {
        $this->matches = $this->confirmedShootouts = [];
        foreach ($index->years() as $year) {
            $facts = $this->reconciler->internationals(
                $index->rows('openfootball/matches', $year),
                $index->rows('openfootball/goals', $year),
                $index->rows('martj42/matches', $year),
                $index->rows('martj42/goals', $year),
                $index->shootouts($year),
            );

            foreach ($facts['matches'] as $fact) {
                if ($fact['source'] === Reconciler::OPENFOOTBALL) {
                    $this->matches[$fact['refs'][0]] = $fact['row'];
                }
            }
            foreach ($facts['shootouts'] as $fact) {
                if ($fact['confirmation'] === Reconciler::CONFIRMED) {
                    $this->confirmedShootouts[] = $fact;
                }
            }
        }
    }

    private function shootouts(): void
    {
        /** @var array<string, array<string, true>> $beat "competition QID|season|loser" => the teams with a confirmed shootout win over it */
        $beat = [];
        $shootouts = [];
        foreach ($this->confirmedShootouts as $fact) {
            $match = $this->matches[$fact['row']['match']];
            $competition = Competitions::qidOf($match['competition']);
            $winner = $fact['row']['winner'];
            $loser = $winner === $match['home'] ? $match['away'] : $match['home'];
            $beat["{$competition}|{$match['season']}|{$loser}"][$winner] = true;
            $shootouts[] = [$fact, $match, $competition, $winner, $loser];
        }

        foreach ($shootouts as [$fact, $match, $competition, $winner, $loser]) {
            $key = 'gen-shootout-'.$match['date'].'-'.mb_strtolower($match['home'].'-'.$match['away']);
            $phrase = self::roundPhrase($match['round']);
            if ($phrase === null) {
                $this->skip('round');

                continue;
            }
            $winnerName = $this->teamName($winner, $match['date']);
            $loserName = $this->teamName($loser, $match['date']);
            $competitionName = $this->competitionName($competition);
            if ($winnerName === null || $loserName === null || $competitionName === null) {
                $this->skip('no_name');

                continue;
            }

            $others = array_diff(
                array_keys($this->openfootballTeams["{$competition}|{$match['season']}"] ?? []),
                [$winner, $loser, ...array_keys($beat["{$competition}|{$match['season']}|{$loser}"])],
            );
            $wrong = $this->wrongNames(
                $this->byHash($key, array_values($others)),
                fn (string $team) => $this->teamName($team, $match['date']),
                [$winnerName, $loserName],
            );
            if ($wrong === null) {
                $this->skip('distractors');

                continue;
            }

            $this->add(
                'shootout', $key, $competition, $this->editionQid($competition, $match['season']), (int) mb_substr($match['date'], 0, 4),
                "Who beat {$loserName} on penalties in the {$competitionName} {$phrase} on {$this->day($match['date'])}?",
                $winnerName, $wrong, [$winner, $loser], $fact['refs'],
            );
        }
    }

    /**
     * A league season's wrong options are the clubs behind the winner in the table; a tournament's the loser of the
     * final, then other teams of the edition.
     *
     * @param  array<string, LeagueTable>  $tables
     */
    private function winners(array $tables, FactIndex $index): void
    {
        $facts = $this->reconciler->winners(OpenfootballFacts::winners($tables, $index), $this->editions)['facts'];

        foreach ($facts as $fact) {
            if ($fact['confirmation'] !== Reconciler::CONFIRMED) {
                continue;
            }
            ['competition' => $competition, 'season' => $season, 'team' => $winner] = $fact['row'];
            $edition = $this->editionOf["{$competition}|{$season}"];
            $key = 'gen-winner-'.mb_strtolower($edition['qid']);
            $year = Season::years($season)[0];
            $date = $edition['start'] ?? (string) $year;
            $name = $this->teamName($winner, $date);
            $competitionName = $this->competitionName($competition);
            if ($name === null || $competitionName === null) {
                $this->skip('no_name');

                continue;
            }

            $type = $this->competitions[$competition]['type'];
            if ($type === CompetitionType::League) {
                $positions = array_filter(
                    array_map(fn (array $row) => $row['position'], $tables["{$competition}|{$season}"]['teams']),
                    fn (?int $position) => $position !== null && $position > 1 && $position <= self::LAST_TABLE_POSITION,
                );
                asort($positions);
                $others = array_keys($positions);
            } else {
                $finals = $index->finals()["{$competition}|{$season}"] ?? [];
                $loser = count($finals) === 1 ? array_values(array_diff([$finals[0]['home'], $finals[0]['away']], [$winner])) : [];
                $rest = array_diff(array_keys($this->openfootballTeams["{$competition}|{$season}"] ?? []), [$winner, ...$loser]);
                $others = [...$loser, ...$this->byHash($key, array_values($rest))];
            }
            $wrong = $this->wrongNames($others, fn (string $team) => $this->teamName($team, $date), [$name]);
            if ($wrong === null) {
                $this->skip('distractors');

                continue;
            }

            $this->add(
                'winner', $key, $competition, $edition['qid'], $year,
                $type === CompetitionType::International
                    ? "Who won the {$competitionName} held in {$year}?"
                    : "Who won the {$this->seasonText($season)} {$competitionName}?",
                $name, $wrong, [$winner], $fact['refs'],
            );
        }
    }

    /**
     * The names of the first three of $candidates that have one, no two alike and none like an excluded name (by
     * norm()); null when there are not three.
     *
     * @param  list<string>  $candidates  QIDs, in the order to take them
     * @param  Closure(string): ?string  $name
     * @param  list<string>  $excluded
     * @return list<string>|null
     */
    private function wrongNames(array $candidates, Closure $name, array $excluded): ?array
    {
        $taken = array_fill_keys(array_map(TextNormalizer::norm(...), $excluded), true);
        $names = [];
        foreach ($candidates as $candidate) {
            $option = $name($candidate);
            if ($option === null || isset($taken[TextNormalizer::norm($option)])) {
                continue;
            }
            $taken[TextNormalizer::norm($option)] = true;
            $names[] = $option;
            if (count($names) === self::WRONG_OPTIONS) {
                return $names;
            }
        }

        return null;
    }

    /**
     * Adds an item unless its question is too long or it is a winner question and a hand-written question of the
     * edition has the same answer.
     * The tags are the competition, the edition, the teams in $subjects and the nation of every national team among
     * them.
     *
     * @param  list<string>  $wrong  the three wrong options
     * @param  list<string>  $subjects  QIDs of the teams the question names or is answered by; the least known of them
     *                                  rates the question
     * @param  list<string>  $refs  of the facts behind the answer
     */
    private function add(string $family, string $key, string $competition, ?string $edition, int $year, string $question, string $answer, array $wrong, array $subjects, array $refs): void
    {
        if (mb_strlen($question) > self::QUESTION_MAX) {
            $this->skip('too_long');

            return;
        }
        if ($family === 'winner' && isset($this->handAnswers[$edition][TextNormalizer::norm($answer)])) {
            $this->skip('hand_written');

            return;
        }

        $tags = [$competition, ...($edition === null ? [] : [$edition])];
        foreach ($subjects as $subject) {
            $tags[] = $subject;
            $nation = $this->nationalTeams[$subject] ?? null;
            if ($nation !== null) {
                $tags[] = $nation;
            }
        }
        $tags = array_values(array_unique($tags));
        usort($tags, fn (string $a, string $b) => (int) mb_substr($a, 1) <=> (int) mb_substr($b, 1));

        $known = array_values(array_intersect_key($this->sitelinks, array_flip($subjects)));

        $this->items[] = [
            'key' => $key,
            'context' => null,
            'question' => $question,
            'options' => $this->byHash($key, [$answer, ...$wrong]),
            'answer' => $answer,
            'facts_as_of' => null,
            'difficulty' => QuickfireDifficulty::level(QuickfireDifficulty::score($family, $competition, $year, $known === [] ? null : min($known))),
            'tags' => $tags,
            'sources' => array_map(fn (string $ref) => ['url' => SourceRefs::url($ref), 'note' => $ref], array_values(array_unique($refs))),
        ];
    }

    /**
     * The items sorted by key, without a question that a hand-written one or a lower key asks (by norm()).
     *
     * @return list<Item>
     */
    private function distinctQuestions(): array
    {
        usort($this->items, fn (array $a, array $b) => strcmp($a['key'], $b['key']));

        $asked = $this->handQuestions;
        $items = [];
        foreach ($this->items as $item) {
            $question = TextNormalizer::norm($item['question']);
            if (isset($asked[$question])) {
                $this->skip('duplicate');

                continue;
            }
            $asked[$question] = true;
            $items[] = $item;
        }

        return $items;
    }

    private function skip(string $reason): void
    {
        $this->skipped[$reason]++;
    }

    /**
     * The values in the order of sha1("<key>|<value>").
     *
     * @param  list<string>  $values
     * @return list<string>
     */
    private function byHash(string $key, array $values): array
    {
        usort($values, fn (string $a, string $b) => sha1("{$key}|{$a}") <=> sha1("{$key}|{$b}"));

        return $values;
    }

    /**
     * A club's pack name, else its catalogue name without a trailing "F.C." or "FC"; a national team's martj42 name on
     * $date (YYYY, YYYY-MM or YYYY-MM-DD), else its nation's name. Wikidata's team names are not used: many are not
     * English.
     */
    private function teamName(string $qid, string $date): ?string
    {
        if (isset($this->clubs[$qid])) {
            return $this->packNames[$qid] ?? (string) preg_replace('/ (?:F\.C\.|FC)$/D', '', $this->clubs[$qid]);
        }
        foreach ($this->teamNames[$qid] ?? [] as $name) {
            if ($this->compareDates($date, $name['from']) >= 0 && $this->compareDates($date, $name['to']) <= 0) {
                return $name['name'];
            }
        }
        $nation = $this->nationalTeams[$qid] ?? null;

        return $nation === null ? null : $this->nations[$nation] ?? null;
    }

    /** Compares two dates as far as both go; 0 when the other is open (null). */
    private function compareDates(string $date, ?string $other): int
    {
        if ($other === null) {
            return 0;
        }
        $length = min(mb_strlen($date), mb_strlen($other));

        return strcmp(mb_substr($date, 0, $length), mb_substr($other, 0, $length));
    }

    private function competitionName(string $qid): ?string
    {
        return $this->packNames[$qid] ?? $this->competitions[$qid]['name'] ?? null;
    }

    private function editionQid(string $competition, string $season): ?string
    {
        return $this->editionOf["{$competition}|{$season}"]['qid'] ?? null;
    }

    /** "30 July 1930". */
    private function day(string $date): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date)?->format('j F Y') ?? $date;
    }

    /** A split season with an en dash ("2015–16"), a one-year season as it is. */
    private function seasonText(string $season): string
    {
        return str_replace('-', '–', $season);
    }
}
