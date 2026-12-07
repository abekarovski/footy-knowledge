<?php

namespace App\Content\Generation;

use App\Catalogue\Identity\NameForms;
use App\Support\AnswerMatcher;
use App\Support\TextNormalizer;
use Closure;

/**
 * Turns the candidates of the five builders into the items of the generated Step by Step file: the accepted short
 * forms of each answer, its 7 clues hardest first, its difficulty and tags. Pure: the same input gives the same items.
 *
 * The clues of a candidate are ordered by ladder rank (1 hardest), equal ranks by the sitelinks of the entity the clue
 * names (fewest first), then by text. The first clue is the first of them that is no bare type (BARE_TYPES), has a
 * predicate (Clue::$match) and is true of at most first_clue_max_candidates entities of the answer's kind, counted by
 * the counter the caller passes; the clues before it are dropped. From it on a clue is kept unless it states a fact a
 * kept clue states, names a key (an edition, an entity or the place) a kept clue names, or is of a type that already
 * has max_per_type kept clues. Of more than 7 clues the first four and the last three stay. Each step carries one
 * source. The difficulty is read from the candidate's rating, else its sitelinks.
 */
final class StepPuzzles
{
    /** Types that say too little to name anybody: never the first clue of a puzzle. */
    public const array BARE_TYPES = ['born', 'position', 'capacity', 'caps'];

    private const int STEPS = 7;

    /** The most words of a guess AnswerMatcher::isName() takes. */
    private const int GUESS_WORDS = 4;

    /** Of more than 7 clues the first four, the hardest, and the last three, the easiest, are kept. */
    private const int HARDEST = 4;

    /** Guesses a club or stadium puzzle never takes: a candidate whose stored spellings pass one is skipped. */
    private const array TYPE_WORDS = ['fc', 'stadium'];

    /**
     * Generic words of club and stadium names a player may type: no short form is added that a guess of one would
     * pass, typos included. Neither this list nor the next one holds the stored spellings of an answer: the
     * catalogue's nickname "City" or "United" stays.
     */
    private const array GENERIC_GUESSES = [
        ...self::TYPE_WORDS,
        'academy', 'arena', 'association', 'athletic', 'borough', 'bowl', 'central', 'centre', 'center', 'city', 'civic',
        'club', 'coliseum', 'community', 'complex', 'county', 'field', 'football', 'ground', 'memorial', 'municipal',
        'national', 'olympic', 'oval', 'park', 'recreation', 'regional', 'rovers', 'rugby', 'school', 'showgrounds',
        'soccer', 'sport', 'sporting', 'sports', 'team', 'town', 'union', 'united', 'university', 'veterans', 'wanderers',
    ];

    /**
     * More words that name no particular club or stadium, mostly from other languages. Only the word itself counts:
     * with typos, "Miejski" would take "Madejski" away and "International" the club "Internacional".
     */
    private const array GENERIC_WORDS = [
        'atletico', 'calcio', 'clube', 'deportivo', 'desportivo', 'dinamo', 'dynamo', 'estadi', 'estadio', 'futbol',
        'futebol', 'gradski', 'international', 'lokomotiv', 'markaziy', 'mestsky', 'miejski', 'nacional', 'olimpico',
        'olympique', 'spartak', 'sportpark', 'stade', 'stadio', 'stadion', 'stadionul', 'torpedo', 'tsentralnyi',
        'universidad',
    ];

    /**
     * @param  array{min_sitelinks: array<string, int>, tiers: array<string, list<int>>, max_per_type: int, first_clue_max_candidates: int}  $config  content.step_by_step (the other keys are the builders')
     * @param  (Closure(string, array<string, int|string>): int)|null  $counter  how many entities of the kind a
     *                                                                           first clue's predicate is true of,
     *                                                                           called only for the clues that can open
     *                                                                           a puzzle, until one does; null counts
     *                                                                           every predicate as 1
     */
    public function __construct(private readonly array $config, private readonly AnswerMatcher $matcher, private readonly ?Closure $counter = null) {}

    /**
     * @param  list<StepCandidate>  $candidates  sorted by kind, then QID number
     * @param  list<array{answer: string, first: string}>  $hand  the answer QID and first step of every hand-written puzzle
     * @param  list<string>  $nationNames
     * @return array{items: list<array<string, mixed>>, skipped: array<string, int>} the items in the order of the
     *                                                                               candidates, and how many were
     *                                                                               skipped for each reason
     */
    public function build(array $candidates, array $hand, array $nationNames): array
    {
        $skipped = ['generic_word' => 0, 'given_name' => 0, 'hand_written' => 0, 'long_name' => 0, 'no_first_clue' => 0, 'repeated_facts' => 0, 'same_first_step' => 0, 'too_few_clues' => 0];
        $shortForms = $this->shortForms($candidates, $nationNames);
        $handAnswers = array_column($hand, 'answer');
        $firstSteps = array_map(fn (array $puzzle): string => TextNormalizer::norm($puzzle['first']), $hand);
        $items = [];

        foreach ($candidates as $candidate) {
            $item = in_array($candidate->qid, $handAnswers, true)
                ? 'hand_written'
                : $this->item($candidate, $shortForms[$candidate->qid] ?? null);

            if (is_array($item)) {
                // Generated puzzles may open alike ("Born in 1987"); only a hand-written puzzle's first step is taken.
                if (in_array(TextNormalizer::norm($item['steps'][0]['text']), $firstSteps, true)) {
                    $item = 'same_first_step';
                } else {
                    $items[] = $item;
                }
            }

            if (is_string($item)) {
                $skipped[$item]++;
            }
        }

        return ['items' => $items, 'skipped' => $skipped];
    }

    private static function number(string $qid): int
    {
        return (int) mb_substr($qid, 1);
    }

    /**
     * The item of one candidate, or why it gives none.
     *
     * @return array{key: string, kind: string, answer: string, name: string, extra_aliases: list<string>, difficulty: int, tags: list<string>, first: array{match: array<string, int|string>, candidates: int}, steps: list<array{type: string, rank: int, fact: string, keys: list<string>, text: string, sources: list<array{url: string, note: string}>}>}|string
     */
    private function item(StepCandidate $candidate, ?string $shortForm): array|string
    {
        $stored = array_map(TextNormalizer::norm(...), [$candidate->name, ...$candidate->aliases]);

        if (in_array($candidate->kind, ['club', 'stadium'], true) && $this->passes(self::TYPE_WORDS, $stored)) {
            return 'generic_word';
        }

        $familyFirst = in_array($candidate->nation, StepAliases::FAMILY_FIRST, true);
        $extra = $this->extraAliases($candidate, $familyFirst, $shortForm, $stored);
        $accepted = [...$stored, ...array_map(TextNormalizer::norm(...), $extra)];

        // No guess solves a puzzle whose every spelling is longer than a guess may be.
        if (! array_any($accepted, fn (string $spelling): bool => count(explode(' ', $spelling)) <= self::GUESS_WORDS)) {
            return 'long_name';
        }

        if ($candidate->kind === 'player') {
            $given = StepAliases::givenName($candidate->name, $familyFirst);

            if ($given !== null && $this->passes([TextNormalizer::norm($given)], $accepted)) {
                return 'given_name';
            }
        }

        $ordered = $this->orderedClues($candidate, $extra, $accepted);
        $first = $this->firstClue($candidate->kind, $ordered);

        if ($first === null) {
            return 'no_first_clue';
        }

        // The clues from the first clue on.
        $open = array_slice($ordered, $first['index']);
        $clues = $this->distinctClues($open);

        if (count($clues) < self::STEPS) {
            return count($open) < self::STEPS ? 'too_few_clues' : 'repeated_facts';
        }

        if (count($clues) > self::STEPS) {
            $clues = [...array_slice($clues, 0, self::HARDEST), ...array_slice($clues, self::HARDEST - self::STEPS)];
        }

        return [
            'key' => $candidate->kind.'-'.mb_strtolower($candidate->qid),
            'kind' => $candidate->kind,
            'answer' => $candidate->qid,
            'name' => $candidate->name,
            'extra_aliases' => $extra,
            'difficulty' => StepDifficulty::level($candidate->rating ?? $candidate->sitelinks, $this->config['tiers'][$candidate->kind]),
            'tags' => $this->tags($candidate, $clues),
            'first' => ['match' => $first['match'], 'candidates' => $first['candidates']],
            'steps' => array_map(fn (Clue $clue): array => [
                'type' => $clue->type,
                'rank' => $clue->rank,
                'fact' => $clue->fact,
                'keys' => $clue->keys,
                'text' => $clue->text,
                'sources' => array_slice($clue->sources, 0, 1),
            ], $clues),
        ];
    }

    /**
     * The short forms of the clubs and stadiums, without the generic ones. A short form two candidates of a kind
     * share goes to the one with more sitelinks, on a tie to the lower QID number.
     *
     * @param  list<StepCandidate>  $candidates
     * @param  list<string>  $nationNames
     * @return array<string, string> by the QID of the candidate that holds it
     */
    private function shortForms(array $candidates, array $nationNames): array
    {
        $holders = [];

        foreach ($candidates as $candidate) {
            $short = match ($candidate->kind) {
                'club' => StepAliases::clubShort($candidate->name, $nationNames),
                'stadium' => StepAliases::stadiumShort($candidate->name, $nationNames),
                default => null,
            };

            if ($short === null || $this->isGeneric(TextNormalizer::norm($short))) {
                continue;
            }

            $key = $candidate->kind.' '.TextNormalizer::norm($short);

            if (! isset($holders[$key]) || $this->isMorePopular($candidate, $holders[$key]['candidate'])) {
                $holders[$key] = ['candidate' => $candidate, 'short' => $short];
            }
        }

        $shortForms = [];

        foreach ($holders as $holder) {
            $shortForms[$holder['candidate']->qid] = $holder['short'];
        }

        return $shortForms;
    }

    /**
     * Whether a short form is generic: made of generic words only, or taken by a guess of one.
     *
     * @param  string  $short  as norm() gives it
     */
    private function isGeneric(string $short): bool
    {
        return array_diff(explode(' ', $short), self::GENERIC_GUESSES, self::GENERIC_WORDS) === []
            || $this->passes(self::GENERIC_GUESSES, [$short]);
    }

    private function isMorePopular(StepCandidate $candidate, StepCandidate $other): bool
    {
        return [$candidate->sitelinks ?? 0, self::number($other->qid)] > [$other->sitelinks ?? 0, self::number($candidate->qid)];
    }

    /**
     * Whether a round that accepts these spellings takes one of the guesses. Both are as norm() gives them, the
     * arguments a round passes to the matcher.
     *
     * @param  list<string>  $guesses
     * @param  list<string>  $accepted
     */
    private function passes(array $guesses, array $accepted): bool
    {
        return array_any($guesses, fn (string $guess): bool => $this->matcher->isName($guess, $accepted));
    }

    /**
     * The short forms accepted besides the stored spellings: a player's family name (also when others share it), the
     * short form of a club or stadium, the other names of a competition.
     *
     * @param  list<string>  $stored  the name and aliases as norm() gives them
     * @return list<string>
     */
    private function extraAliases(StepCandidate $candidate, bool $familyFirst, ?string $shortForm, array $stored): array
    {
        $forms = match ($candidate->kind) {
            'player' => [StepAliases::familyName($candidate->name, $familyFirst)],
            'club', 'stadium' => [$shortForm],
            'competition' => StepAliases::competition($candidate->qid),
            default => [],
        };
        $extra = [];

        foreach ($forms as $form) {
            $norm = TextNormalizer::norm($form);

            if ($form !== null && $norm !== '' && ! in_array($norm, $stored, true)) {
                $extra[] = $form;
                $stored[] = $norm;
            }
        }

        return $extra;
    }

    /**
     * The clues that give the answer away neither by a word of its names nor by words the round would take as a guess
     * ("Seville" for Sevilla), hardest first: by rank, then the sitelinks of the entity the clue names, then the
     * text. Of clues with the same words only the first stays.
     *
     * @param  list<string>  $extra
     * @param  list<string>  $accepted  the spellings a round of the item accepts, as norm() gives them
     * @return list<Clue>
     */
    private function orderedClues(StepCandidate $candidate, array $extra, array $accepted): array
    {
        $answerWords = StepAliases::answerWords([$candidate->name, ...$candidate->aliases, ...$extra]);
        $ordered = $candidate->clues;
        usort($ordered, fn (Clue $a, Clue $b): int => [$a->rank, $a->sitelinks] <=> [$b->rank, $b->sitelinks] ?: strcmp($a->text, $b->text));
        $clues = [];

        foreach ($ordered as $clue) {
            $words = NameForms::tokens($clue->text);

            if (array_intersect($words, $answerWords) === [] && ! $this->holdsGuess($words, $accepted)) {
                $clues[implode(' ', $words)] ??= $clue;
            }
        }

        return array_values($clues);
    }

    /**
     * The first clue that can open a puzzle: no bare type, a predicate, true of 1 to first_clue_max_candidates
     * entities of the kind. Counts only as far as it needs.
     *
     * @param  list<Clue>  $clues  in order
     * @return array{index: int, match: array<string, int|string>, candidates: int}|null
     */
    private function firstClue(string $kind, array $clues): ?array
    {
        foreach ($clues as $index => $clue) {
            if ($clue->match === null || in_array($clue->type, self::BARE_TYPES, true)) {
                continue;
            }

            $candidates = $this->counter === null ? 1 : ($this->counter)($kind, $clue->match);

            if ($candidates >= 1 && $candidates <= $this->config['first_clue_max_candidates']) {
                return ['index' => $index, 'match' => $clue->match, 'candidates' => $candidates];
            }
        }

        return null;
    }

    /**
     * The clues kept from the first one on, in order: a clue is dropped when a kept one states its fact (a clue
     * without a fact never clashes), names one of its keys, or is of a type that has max_per_type kept clues already.
     *
     * @param  list<Clue>  $clues
     * @return list<Clue>
     */
    private function distinctClues(array $clues): array
    {
        $max = $this->config['max_per_type'];
        $facts = [];
        $keys = [];
        $types = [];
        $kept = [];

        foreach ($clues as $clue) {
            if (($clue->fact !== '' && isset($facts[$clue->fact]))
                || ($types[$clue->type] ?? 0) >= $max
                || array_any($clue->keys, fn (string $key): bool => isset($keys[$key]))) {
                continue;
            }

            $facts[$clue->fact] = true;
            $types[$clue->type] = ($types[$clue->type] ?? 0) + 1;
            foreach ($clue->keys as $key) {
                $keys[$key] = true;
            }
            $kept[] = $clue;
        }

        return $kept;
    }

    /**
     * Whether words that follow each other in a clue, typed as a guess, are taken as the answer.
     *
     * @param  list<string>  $words  of the clue, as norm() gives them
     * @param  list<string>  $accepted
     */
    private function holdsGuess(array $words, array $accepted): bool
    {
        for ($start = 0; $start < count($words); $start++) {
            for ($length = 1; $length <= min(self::GUESS_WORDS, count($words) - $start); $length++) {
                $guess = implode(' ', array_slice($words, $start, $length));
                // The matcher allows two typos at most: spellings that differ more in length need no comparing.
                $close = array_values(array_filter($accepted, fn (string $spelling): bool => abs(mb_strlen($spelling) - mb_strlen($guess)) <= 2));

                if ($this->passes([$guess], $close)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The answer, its own tags and what the kept clues name, each once, by QID number.
     *
     * @param  list<Clue>  $clues
     * @return list<string>
     */
    private function tags(StepCandidate $candidate, array $clues): array
    {
        $tags = [$candidate->qid, ...$candidate->tags];

        foreach ($clues as $clue) {
            array_push($tags, ...$clue->tags);
        }

        $tags = array_values(array_unique($tags));
        usort($tags, fn (string $a, string $b): int => self::number($a) <=> self::number($b));

        return $tags;
    }
}
