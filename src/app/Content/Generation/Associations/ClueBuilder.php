<?php

namespace App\Content\Generation\Associations;

use App\Enums\EntityKind;
use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;

/**
 * The column of one generated answer: its name, the short forms it also takes and four clues, or nothing when the
 * answer cannot carry a column: what it takes names nobody in particular, or no guess the matcher allows names it. A person, club, stadium or national team has a fixed list of clue facts, tried in
 * order; the link fact of the puzzle is left out. A clue is at most CLUE_MAX characters and shares no word with the
 * answer or the final (WordFilter). The four together fit no other eligible entity of the answer's kind: facts are
 * compared by what the player reads, so two players of one name count as the same clue.
 *
 * @phpstan-import-type Source from SourceUrl
 * @phpstan-import-type SpellFact from CatalogueFacts
 * @phpstan-import-type StadiumFact from CatalogueFacts
 *
 * @phpstan-type Cite array{source: Source, retrieved: string|null}
 * @phpstan-type Clue array{text: string, match: string, cite: Cite}
 * @phpstan-type Candidate array{id: string, text: string, match: string, cite: Cite}
 * @phpstan-type Column array{id: int, name: string, clues: list<string>, extra_aliases: list<string>, cites: list<Cite>}
 */
final class ClueBuilder
{
    public const int CLUES = 4;

    public const int CLUE_MAX = 24;

    /** A club or stadium name without its generic words is an extra alias when its norm() has this many characters. */
    public const int SHORT_MIN = 4;

    /** @var list<string> a club or stadium column that takes one of these takes any club or stadium */
    private const array OVERBROAD = ['FC', 'Club', 'Stadium', 'Stadion', 'Estadio', 'Stade', 'Arena', 'Park'];

    /** @var array<int, array<int, array{apps: int|null, year: int|null, spell: SpellFact}>> person => club => non-loan spells there */
    private array $clubsOf = [];

    /** @var array<int, array<int, SpellFact>> club or national team => person => the non-loan spell cited */
    private array $playersOf = [];

    /** @var array<int, list<int>> person => the clubs of their non-loan spells, the clue order */
    private array $clubOrder = [];

    /** @var array<int, list<int>> club or national team => the people of its non-loan spells, the best known first */
    private array $playerOrder = [];

    /** @var array<int, StadiumFact> club => the home stadium a clue names */
    private array $homeStadium = [];

    /** @var array<int, StadiumFact> stadium => the home club a clue names */
    private array $homeClub = [];

    /** @var array<string, array<string, array<int, true>>> entity kind => clue fact => the eligible entities it fits */
    private array $fits = [];

    /** @var array<string, int> family name norm => eligible people with it */
    private array $families = [];

    public function __construct(private readonly CatalogueFacts $facts, private readonly AnswerMatcher $matcher)
    {
        $this->indexSpells();
        $this->indexStadiums();
        $this->indexColumns();
    }

    /**
     * A fact row's source, or the entity's Wikidata item for a row or an entity column without a ref.
     *
     * @return Cite
     */
    public static function cite(?string $ref, string $table, ?string $retrieved, string $qid, string $column): array
    {
        return [
            'source' => $ref === null ? SourceUrl::ofEntity($qid, "{$table}.{$column}") : SourceUrl::ofRef($ref, $table, $retrieved),
            'retrieved' => $ref === null ? null : $retrieved,
        ];
    }

    /** @return list<int> the clubs the person played at, not on loan */
    public function clubsOf(int $person): array
    {
        return $this->clubOrder[$person] ?? [];
    }

    /** @return list<int> the people who played for the club or national team, not on loan, the best known first */
    public function playersOf(int $team): array
    {
        return $this->playerOrder[$team] ?? [];
    }

    /** @return Cite the source of the person's spell at the club or national team */
    public function spellCite(int $person, int $team): array
    {
        $spell = $this->playersOf[$team][$person];

        return self::cite($spell['ref'], 'spells', $spell['retrieved'], $this->facts->qid($person), 'team_id');
    }

    /**
     * @param  array<string, true>  $excluded  the ids of the link facts, never a clue
     * @param  array<string, true>  $finalWords  WordFilter::words() of the final
     * @return Column|null
     */
    public function column(int $answer, array $excluded, array $finalWords): ?array
    {
        $name = $this->facts->shown($answer);
        if (TextNormalizer::norm($name) === '') {
            return null;
        }
        $extra = $this->extraAliases($answer, $name);
        $accepted = array_values(array_unique([...$this->facts->aliasNorms($answer), ...array_map(TextNormalizer::norm(...), $extra)]));
        if (! $this->nameable($accepted) || $this->tooBroad($answer, $accepted)) {
            return null;
        }

        $words = WordFilter::words($name, ...$this->facts->aliases($answer), ...$extra);
        $usable = fn (array $candidate) => ! isset($excluded[$candidate['id']])
            && TextNormalizer::norm($candidate['text']) !== ''
            && mb_strlen($candidate['text']) <= self::CLUE_MAX
            && ! WordFilter::clashes($candidate['text'], $words)
            && ! WordFilter::clashes($candidate['text'], $finalWords);

        $candidates = [];
        foreach ($this->candidates($answer, $usable) as $candidate) {
            $candidates[TextNormalizer::norm($candidate['text'])] ??= $candidate;
        }
        $clues = $this->unique($this->facts->kind($answer), array_values($candidates));

        return $clues === null ? null : [
            'id' => $answer,
            'name' => $name,
            'clues' => array_column($clues, 'text'),
            'extra_aliases' => $extra,
            'cites' => array_column($clues, 'cite'),
        ];
    }

    /**
     * The short forms the column takes besides the entity's aliases, and the shown name when it is none of them.
     *
     * @return list<string>
     */
    private function extraAliases(int $answer, string $name): array
    {
        $full = $this->facts->entities[$answer]['name'];
        $forms = [$name];
        switch ($this->facts->kind($answer)) {
            case EntityKind::Person:
                $family = AnswerForms::familyName($full);
                if ($family !== null) {
                    $norm = TextNormalizer::norm($family);
                    if (($this->families[$norm] ?? 0) === 1 && ! $this->facts->taken($norm, $answer)) {
                        $forms[] = $family;
                    }
                }
                break;
            case EntityKind::Club:
            case EntityKind::Stadium:
                $short = AnswerForms::withoutGeneric($full);
                if ($short !== null) {
                    $norm = TextNormalizer::norm($short);
                    if (mb_strlen($norm) >= self::SHORT_MIN && ! $this->facts->taken($norm, $answer)) {
                        $forms[] = $short;
                    }
                }
                foreach (AnswerForms::shortNames($this->facts->qid($answer)) as $known) {
                    if (! $this->facts->taken(TextNormalizer::norm($known), $answer)) {
                        $forms[] = $known;
                    }
                }
                break;
            case EntityKind::NationalTeam:
                $nation = $this->facts->nationOfTeam($answer);
                if ($nation !== null) {
                    $forms[] = $this->facts->entities[$nation]['name'];
                }
                break;
            default:
        }

        $held = array_flip($this->facts->aliasNorms($answer));
        $extra = [];
        foreach ($forms as $form) {
            $norm = TextNormalizer::norm($form);
            if ($norm !== '' && ! isset($held[$norm])) {
                $extra[$norm] ??= $form;
            }
        }
        $extra = array_values($extra);
        sort($extra, SORT_STRING);

        return $extra;
    }

    /**
     * Whether a player can solve the column: the matcher takes one of its own forms as a guess. It refuses a guess of
     * more than four words, so an answer whose forms are all longer can never be named.
     *
     * @param  list<string>  $accepted  what the column takes, as norm() gives it
     */
    private function nameable(array $accepted): bool
    {
        return array_filter($accepted, fn (string $form) => $this->matcher->isName($form, $accepted)) !== [];
    }

    /**
     * Whether the column would take a guess that names nobody in particular: a person's first name, a generic word of a
     * club or stadium.
     *
     * @param  list<string>  $accepted  as for nameable()
     */
    private function tooBroad(int $answer, array $accepted): bool
    {
        $kind = $this->facts->kind($answer);
        if ($kind === EntityKind::Person) {
            $words = preg_split('/\s+/u', $this->facts->entities[$answer]['name'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $first = TextNormalizer::norm($words[0] ?? '');

            return count($words) > 1 && $first !== ''
                && ! in_array(str_replace(' ', '', $first), AnswerForms::PARTICLES, true)
                && $this->matcher->isName($first, $accepted);
        }
        if ($kind === EntityKind::Club || $kind === EntityKind::Stadium) {
            foreach (self::OVERBROAD as $word) {
                if ($this->matcher->isName(TextNormalizer::norm($word), $accepted)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The first CLUES candidates that fit this answer only; while they fit more, the fourth gives way to the next ones in
     * order, then the third.
     *
     * @param  list<Candidate>  $candidates
     * @return list<Candidate>|null
     */
    private function unique(EntityKind $kind, array $candidates): ?array
    {
        $count = count($candidates);
        for ($third = 2; $third < $count - 1; $third++) {
            for ($fourth = $third + 1; $fourth < $count; $fourth++) {
                $chosen = [$candidates[0], $candidates[1], $candidates[$third], $candidates[$fourth]];
                if ($this->fitsOne($kind, array_column($chosen, 'match'))) {
                    return $chosen;
                }
            }
        }

        return null;
    }

    /** @param  list<string>  $matches */
    private function fitsOne(EntityKind $kind, array $matches): bool
    {
        $sets = array_map(fn (string $match) => $this->fits[$kind->value][$match] ?? [], $matches);
        usort($sets, fn (array $a, array $b) => count($a) <=> count($b));
        $left = array_shift($sets) ?? [];
        foreach ($sets as $set) {
            $left = array_intersect_key($left, $set);
        }

        return count($left) === 1;
    }

    /**
     * The clue facts of the answer in the order they are tried. Where a list gives several (clubs of a person, players of
     * a team), only usable ones take a place.
     *
     * @param  callable(Candidate): bool  $usable
     * @return list<Candidate>
     */
    private function candidates(int $answer, callable $usable): array
    {
        $qid = $this->facts->qid($answer);
        $column = fn (string $table, string $name, ?string $of = null) => self::cite(null, $table, null, $of ?? $qid, $name);
        $list = [];

        switch ($this->facts->kind($answer)) {
            case EntityKind::Person:
                $person = $this->facts->people[$answer] ?? null;
                $clubs = array_values(array_filter(array_map(fn (int $club) => [
                    'id' => "c:{$club}", 'text' => $this->facts->shown($club), 'match' => $this->match('c', $this->facts->shown($club)),
                    'cite' => $this->spellCite($answer, $club),
                ], $this->clubsOf($answer)), $usable));
                $list = array_slice($clubs, 0, 2);
                if ($person !== null) {
                    $list[] = $this->nationClue($person['nation_id'], $column('people', 'nation_id'));
                    if ($person['position'] !== null) {
                        $list[] = $this->plain('p', $person['position'], ucfirst($person['position']), $column('people', 'position'));
                    }
                    if ($person['born_year'] !== null) {
                        $list[] = $this->plain('y', (string) $person['born_year'], "Born {$person['born_year']}", $column('people', 'born_year'));
                    }
                }
                $list = [...$list, ...array_slice($clubs, 2, 1)];
                break;

            case EntityKind::Club:
                $club = $this->facts->clubs[$answer] ?? null;
                if ($club !== null) {
                    $list[] = $this->nationClue($club['nation_id'], $column('clubs', 'nation_id'));
                    $list[] = $this->cityClue($club['city'], $column('clubs', 'city'));
                    if ($club['founded_year'] !== null) {
                        $list[] = $this->plain('f', (string) $club['founded_year'], "Founded {$club['founded_year']}", $column('clubs', 'founded_year'));
                    }
                }
                if (isset($this->homeStadium[$answer])) {
                    $row = $this->homeStadium[$answer];
                    $text = $this->facts->shown($row['stadium']);
                    $list[] = [
                        'id' => "s:{$row['stadium']}", 'text' => $text, 'match' => $this->match('s', $text),
                        'cite' => self::cite($row['ref'], 'club_stadiums', $row['retrieved'], $qid, 'stadium_id'),
                    ];
                }
                $list = [...$list, ...array_slice($this->playerClues($answer, $usable), 0, 2)];
                break;

            case EntityKind::Stadium:
                $stadium = $this->facts->stadiums[$answer] ?? null;
                if ($stadium !== null) {
                    $list[] = $this->cityClue($stadium['city'], $column('stadiums', 'city'));
                    $list[] = $this->nationClue($stadium['nation_id'], $column('stadiums', 'nation_id'));
                    if ($stadium['capacity'] !== null) {
                        $list[] = $this->plain('cap', (string) $stadium['capacity'], 'Capacity '.number_format($stadium['capacity']), $column('stadiums', 'capacity'));
                    }
                    if ($stadium['opened_year'] !== null) {
                        $list[] = $this->plain('o', (string) $stadium['opened_year'], "Opened {$stadium['opened_year']}", $column('stadiums', 'opened_year'));
                    }
                }
                if (isset($this->homeClub[$answer])) {
                    $row = $this->homeClub[$answer];
                    $text = $this->facts->shown($row['club']);
                    $list[] = [
                        'id' => "h:{$row['club']}", 'text' => $text, 'match' => $this->match('h', $text),
                        'cite' => self::cite($row['ref'], 'club_stadiums', $row['retrieved'], $this->facts->qid($row['club']), 'stadium_id'),
                    ];
                }
                break;

            case EntityKind::NationalTeam:
                $nation = $this->facts->nationOfTeam($answer);
                $columns = $nation === null ? null : ($this->facts->nations[$nation] ?? null);
                $players = $this->playerClues($answer, $usable);
                if ($nation !== null && ($columns['confederation'] ?? null) !== null) {
                    $list[] = $this->plain('conf', $columns['confederation'], $columns['confederation'], $column('nations', 'confederation', $this->facts->qid($nation)));
                }
                $list = [...$list, ...array_slice($players, 0, 2)];
                if ($nation !== null && ($columns['fifa_code'] ?? null) !== null) {
                    $list[] = $this->plain('code', $columns['fifa_code'], "Code {$columns['fifa_code']}", $column('nations', 'fifa_code', $this->facts->qid($nation)));
                }
                $list = [...$list, ...array_slice($players, 2, 1)];
                break;

            default:
        }

        return array_values(array_filter($list, fn (?array $candidate) => $candidate !== null && $usable($candidate)));
    }

    /**
     * @param  callable(Candidate): bool  $usable
     * @return list<Candidate> the usable players of a club or national team, the best known first
     */
    private function playerClues(int $team, callable $usable): array
    {
        $clues = [];
        foreach ($this->playersOf($team) as $person) {
            $name = $this->facts->shown($person);
            $clue = ['id' => "q:{$person}", 'text' => $name, 'match' => $this->match('q', $name), 'cite' => $this->spellCite($person, $team)];
            if ($usable($clue)) {
                $clues[] = $clue;
            }
            if (count($clues) === 3) {
                break;
            }
        }

        return $clues;
    }

    /**
     * @param  Cite  $cite
     * @return Candidate|null
     */
    private function nationClue(?int $nation, array $cite): ?array
    {
        if ($nation === null) {
            return null;
        }
        $text = $this->facts->nationShown($nation);

        return ['id' => "n:{$nation}", 'text' => $text, 'match' => $this->match('n', $text), 'cite' => $cite];
    }

    /**
     * @param  Cite  $cite
     * @return Candidate|null
     */
    private function cityClue(?string $city, array $cite): ?array
    {
        return $city === null ? null : ['id' => 't:'.TextNormalizer::norm($city), 'text' => $city, 'match' => $this->match('t', $city), 'cite' => $cite];
    }

    /**
     * A fact that is a value, not an entity.
     *
     * @param  Cite  $cite
     * @return Candidate
     */
    private function plain(string $type, string $value, string $text, array $cite): array
    {
        return ['id' => "{$type}:{$value}", 'text' => $text, 'match' => $this->match($type, $value), 'cite' => $cite];
    }

    private function match(string $type, string $value): string
    {
        return "{$type}:".TextNormalizer::norm($value);
    }

    private function fit(int $id, string $type, string $value): void
    {
        $this->fits[$this->facts->kind($id)->value][$this->match($type, $value)][$id] = true;
    }

    private function indexSpells(): void
    {
        // Of several spells of one person at one team, the one with the lowest ref is cited: no row order decides.
        $earlier = fn (array $a, array $b) => [$a['ref'] === null, $a['ref'], $a['retrieved']] < [$b['ref'] === null, $b['ref'], $b['retrieved']];
        foreach ($this->facts->spells as $spell) {
            ['person' => $person, 'team' => $team] = $spell;
            $club = $this->facts->kind($team) === EntityKind::Club;
            // Any spell, a loan too, is a fact the entity fits.
            if ($club) {
                $this->fit($person, 'c', $this->facts->shown($team));
            }
            $this->fit($team, 'q', $this->facts->shown($person));
            if ($spell['loan']) {
                continue;
            }
            if (! isset($this->playersOf[$team][$person]) || $earlier($spell, $this->playersOf[$team][$person])) {
                $this->playersOf[$team][$person] = $spell;
            }
            if ($club) {
                $at = $this->clubsOf[$person][$team] ?? ['apps' => null, 'year' => null, 'spell' => $spell];
                if ($spell['apps'] !== null) {
                    $at['apps'] = max($at['apps'] ?? 0, $spell['apps']);
                }
                if ($spell['year'] !== null) {
                    $at['year'] = min($at['year'] ?? PHP_INT_MAX, $spell['year']);
                }
                $this->clubsOf[$person][$team] = $at;
            }
        }

        foreach ($this->clubsOf as $person => $clubs) {
            $ids = array_keys($clubs);
            // Most league appearances first (unknown last), then the earlier start (unknown last), then the QID.
            usort($ids, fn (int $a, int $b) => [$clubs[$a]['apps'] === null, -($clubs[$a]['apps'] ?? 0), $clubs[$a]['year'] ?? PHP_INT_MAX, $this->facts->entities[$a]['number']]
                <=> [$clubs[$b]['apps'] === null, -($clubs[$b]['apps'] ?? 0), $clubs[$b]['year'] ?? PHP_INT_MAX, $this->facts->entities[$b]['number']]);
            $this->clubOrder[$person] = $ids;
        }
        foreach ($this->playersOf as $team => $players) {
            $ids = array_keys($players);
            usort($ids, $this->facts->compare(...));
            $this->playerOrder[$team] = $ids;
        }
    }

    private function indexStadiums(): void
    {
        $key = fn (array $row, int $other) => [
            $row['to'] !== null, -($row['to'] ?? 0), -($row['from'] ?? PHP_INT_MIN + 1), -$this->facts->sitelinks($other), $this->facts->entities[$other]['number'],
            $row['ref'] === null, $row['ref'],
        ];
        foreach ($this->facts->clubStadiums as $row) {
            ['club' => $club, 'stadium' => $stadium] = $row;
            $this->fit($club, 's', $this->facts->shown($stadium));
            $this->fit($stadium, 'h', $this->facts->shown($club));
            // The current one (no to_year), else the latest.
            if (! isset($this->homeStadium[$club]) || $key($row, $stadium) < $key($this->homeStadium[$club], $this->homeStadium[$club]['stadium'])) {
                $this->homeStadium[$club] = $row;
            }
            if (! isset($this->homeClub[$stadium]) || $key($row, $club) < $key($this->homeClub[$stadium], $this->homeClub[$stadium]['club'])) {
                $this->homeClub[$stadium] = $row;
            }
        }
    }

    private function indexColumns(): void
    {
        foreach ($this->facts->entities as $id => $entity) {
            switch ($entity['kind']) {
                case EntityKind::Person:
                    $person = $this->facts->people[$id] ?? null;
                    if ($person !== null) {
                        if ($person['nation_id'] !== null) {
                            $this->fit($id, 'n', $this->facts->nationShown($person['nation_id']));
                        }
                        if ($person['position'] !== null) {
                            $this->fit($id, 'p', $person['position']);
                        }
                        if ($person['born_year'] !== null) {
                            $this->fit($id, 'y', (string) $person['born_year']);
                        }
                    }
                    $family = AnswerForms::familyName($entity['name']);
                    if ($family !== null) {
                        $norm = TextNormalizer::norm($family);
                        $this->families[$norm] = ($this->families[$norm] ?? 0) + 1;
                    }
                    break;
                case EntityKind::Club:
                case EntityKind::Stadium:
                    $row = $this->facts->clubs[$id] ?? $this->facts->stadiums[$id] ?? null;
                    if ($row === null) {
                        break;
                    }
                    if ($row['nation_id'] !== null) {
                        $this->fit($id, 'n', $this->facts->nationShown($row['nation_id']));
                    }
                    if ($row['city'] !== null) {
                        $this->fit($id, 't', $row['city']);
                    }
                    foreach (['founded_year' => 'f', 'capacity' => 'cap', 'opened_year' => 'o'] as $column => $type) {
                        if (($row[$column] ?? null) !== null) {
                            $this->fit($id, $type, (string) $row[$column]);
                        }
                    }
                    break;
                case EntityKind::NationalTeam:
                    $nation = $this->facts->nationOfTeam($id);
                    $columns = $nation === null ? null : ($this->facts->nations[$nation] ?? null);
                    if (($columns['confederation'] ?? null) !== null) {
                        $this->fit($id, 'conf', $columns['confederation']);
                    }
                    if (($columns['fifa_code'] ?? null) !== null) {
                        $this->fit($id, 'code', $columns['fifa_code']);
                    }
                    break;
                default:
            }
        }
    }
}
