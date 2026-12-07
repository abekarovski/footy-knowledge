<?php

namespace App\Content\Generation;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The repetition and first-clue audit of the generated Step by Step file (#135), on the decoded items of either file
 * format: the old one (a step has `type`, `rank`, `fact`, `text`, `sources`) and the new one (a step also has `keys`,
 * the item has `first`). Before and after numbers come from the same measures, so they sit side by side in one table.
 *
 * Measures per answer kind, counted in pairs of steps of one puzzle (`shared_fact`, `shared_key`, `contained`,
 * `same_edition`, `same_entity`), in steps (`types`, `shirt_world_cup`) or in puzzles (the others):
 *
 * - `bare_first`: step 1 is a `born`, `position`, `capacity` or `caps` clue.
 * - `shared_fact`: two steps with the same non-empty `fact`.
 * - `shared_key`: two steps with a key in common; `same_edition` (an `edition:` key) and `same_entity` (an `entity:`
 *   key) are the two kinds of key a pair shares, a pair sharing both counts in both.
 * - `contained`: the keys of one step are a non-empty, proper subset of the other's.
 * - `locations`: puzzles with more than one location clue (a step with the key `place`).
 * - `over_type`: puzzles with more steps of one type than the allowed number.
 * - `not_seven`: puzzles without 7 steps; `not_one_source`: puzzles with a step without exactly one source.
 * - `shirt_world_cup`: steps like "Wore number 10 at the 2022 FIFA World Cup", with or without the nation.
 *
 * An old step has no keys, so they are derived from its type, fact and text (`keysOf()`). A name in a text and a QID in
 * a fact are two spellings of one entity, so an old key is spelled the same way for every type that can name the same
 * thing: a person, club or stadium QID where the fact has it and no other type names it, else the name as the text
 * gives it with a `~` in front (`entity:~Argentina`, `edition:~2022 FIFA World Cup`). Old and new keys are never
 * compared with each other: a puzzle is in one format.
 */
final class StepAudit
{
    /** The answer kinds, in the order tables list them. */
    public const array KINDS = ['player', 'club', 'nation', 'stadium', 'competition'];

    /** The types of a step that name nobody: never a first clue. */
    public const array BARE_TYPES = ['born', 'position', 'capacity', 'caps'];

    /** The measures counted per kind, with the heading of their table. */
    public const array MEASURES = [
        'puzzles' => 'Puzzles',
        'bare_first' => 'Puzzles whose first clue is a bare Born in, Played as, Holds or Won caps clue',
        'shared_fact' => 'Pairs of clues stating the same fact',
        'shared_key' => 'Pairs of clues sharing a key',
        'contained' => 'Pairs of clues where one clue\'s keys contain the other\'s',
        'same_edition' => 'Pairs of clues naming the same edition',
        'same_entity' => 'Pairs of clues naming the same club, nation, person or stadium',
        'locations' => 'Puzzles with more than one location clue',
        'over_type' => 'Puzzles with more clues of one type than allowed',
        'not_seven' => 'Puzzles without 7 clues',
        'not_one_source' => 'Puzzles with a clue that has not exactly one source',
        'shirt_world_cup' => 'Uses of "Wore number N ... World Cup"',
    ];

    /** The catalogue tables that hold the facts a clue's source references point at. */
    private const array SOURCE_TABLES = ['spells', 'squads', 'goals', 'honours', 'edition_teams', 'club_stadiums', 'matches', 'shootouts'];

    private const int CHUNK = 1000;

    /**
     * @param  list<array<string, mixed>>  $items  the decoded items of the generated file
     * @param  int  $maxPerType  content.step_by_step.max_per_type
     * @return array{kinds: array<string, array<string, mixed>>, violations: list<string>}
     */
    public static function report(array $items, int $maxPerType = 1): array
    {
        $kinds = [];
        $violations = [];

        foreach (self::KINDS as $kind) {
            $kinds[$kind] = self::blank();
        }

        foreach ($items as $item) {
            $kind = (string) $item['kind'];
            $kinds[$kind] ??= self::blank();
            self::audit($item, $kind, $maxPerType, $kinds[$kind], $violations);
        }

        return ['kinds' => $kinds, 'violations' => $violations];
    }

    /**
     * Recounts the predicate of every item's `first` against the synced catalogue: a violation when the count differs
     * from the stored `candidates`, exceeds $max, or the item has no usable `first`.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<string>
     */
    public static function firstClues(array $items, FirstClueCounter $counter, int $max): array
    {
        $violations = [];

        foreach ($items as $item) {
            $label = (string) ($item['key'] ?? '?');
            $first = $item['first'] ?? null;

            if (! is_array($first) || ! is_array($first['match'] ?? null) || ! is_int($first['candidates'] ?? null)) {
                $violations[] = "$label: first: missing or malformed";

                continue;
            }

            try {
                $count = $counter->count((string) $item['kind'], $first['match']);
            } catch (InvalidArgumentException $exception) {
                $violations[] = "$label: first: {$exception->getMessage()}";

                continue;
            }

            if ($count !== $first['candidates']) {
                $violations[] = "$label: first: counted $count, stored {$first['candidates']}";
            }

            if ($count > $max) {
                $violations[] = "$label: first: counted $count, more than $max";
            }
        }

        return $violations;
    }

    /**
     * The sources of every step looked up by their reference in the catalogue's fact tables: a row of confirmation
     * `conflicting` is a violation.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<string>
     */
    public static function conflicting(array $items): array
    {
        $where = [];

        foreach ($items as $item) {
            foreach ($item['steps'] as $i => $step) {
                $ref = self::reference((string) ($step['sources'][0]['note'] ?? ''));

                if ($ref !== null) {
                    $where[$ref][] = $item['key'].' step '.($i + 1);
                }
            }
        }

        $violations = [];

        foreach (self::SOURCE_TABLES as $table) {
            foreach (array_chunk(array_keys($where), self::CHUNK) as $refs) {
                $rows = DB::table($table)
                    ->where('confirmation', 'conflicting')
                    ->where(fn ($query) => $query->whereIn('source_ref', $refs)->orWhereIn('second_source_ref', $refs))
                    ->get(['source_ref', 'second_source_ref']);

                foreach ($rows as $row) {
                    foreach ([$row->source_ref, $row->second_source_ref] as $ref) {
                        foreach ($where[$ref] ?? [] as $place) {
                            $violations[] = "$place: conflicting: $table row $ref";
                        }
                    }
                }
            }
        }

        return array_values(array_unique($violations));
    }

    /**
     * The reference of a source note ("Wikidata P54: q615$ABC, retrieved 2026-12-01 (1 of 3 rows)"): the text after the
     * last ": ", cut before ", retrieved " and " (1 of ". Null for a note without one.
     */
    public static function reference(string $note): ?string
    {
        $at = mb_strrpos($note, ': ');

        if ($at === false) {
            return null;
        }

        $ref = mb_substr($note, $at + 2);

        foreach ([', retrieved ', ' (1 of '] as $cut) {
            $ref = explode($cut, $ref)[0];
        }

        return $ref === '' ? null : $ref;
    }

    /**
     * What a step names. A new step carries `keys`; an old one gets them derived (see the class comment).
     *
     * @param  array<string, mixed>  $step
     * @return list<string>
     */
    public static function keysOf(array $step, string $kind): array
    {
        if (array_key_exists('keys', $step)) {
            return array_values(array_map(strval(...), (array) $step['keys']));
        }

        $type = (string) ($step['type'] ?? '');
        $text = (string) ($step['text'] ?? '');
        $qid = str_contains((string) ($step['fact'] ?? ''), ':') ? explode(':', (string) $step['fact'], 2)[1] : null;
        $edition = fn (string $name): string => 'edition:~'.$name;
        $named = fn (string $name): string => 'entity:~'.$name;
        $keys = [];
        $match = fn (string $pattern): ?array => preg_match($pattern, $text, $found) === 1 ? $found : null;

        switch ($kind.'/'.$type) {
            case 'player/club':
            case 'player/league_goals':
            case 'club/player':
            case 'club/stadium':
            case 'club/nation':
            case 'nation/scorer':
            case 'nation/caps':
            case 'nation/club':
            case 'stadium/club':
                $keys = $qid === null ? [] : ['entity:'.$qid];
                break;
            case 'stadium/nation':
                $keys = $qid === null ? ['place'] : ['entity:'.$qid, 'place'];
                break;
            case 'stadium/city':
            case 'stadium/confederation':
                $keys = ['place'];
                break;
            case 'player/caps':
            case 'player/nt_goals':
                $found = $match('/ for (.+)$/u');
                $keys = $found === null ? [] : [$named($found[1])];
                break;
            case 'player/title':
                $found = $match('/^Won the (.+) with (.+)$/u');
                $keys = $found === null ? [] : [$edition($found[1]), $named($found[2])];
                break;
            case 'player/shirt':
            case 'player/tournament_goals':
            case 'nation/appearance':
                $found = $match('/ at the (.+)$/u');
                $keys = $found === null ? [] : [$edition($found[1])];
                break;
            case 'nation/result':
                $found = $match('/^Beat (.+) \d+-\d+ at the (.+)$/u');
                $keys = $found === null ? [] : [$named($found[1]), $edition($found[2])];
                break;
            case 'nation/honour':
            case 'club/honour':
                $found = $match('/^Won the (.+)$/u');
                $keys = $found === null ? [] : [$edition($found[1])];
                break;
            case 'competition/entrant':
                $found = $match('/^(.+) played in it in (\S+)$/u');
                $keys = $found === null ? [] : [$named($found[1]), $edition($found[2])];
                break;
            case 'competition/result':
                $found = $match('/^(.+) beat (.+) \d+-\d+ in it in (\S+)$/u');
                $keys = $found === null ? [] : [$named($found[1]), $named($found[2]), $edition($found[3])];
                break;
            case 'competition/winners':
                $found = $match('/^Won by (.+) in (\S+)$/u');
                $keys = $found === null ? [] : [$named($found[1]), $edition($found[2])];
                break;
        }

        return $keys;
    }

    /**
     * One table per measure: a row per kind and a total, a column Before and, with $after, After. Then the clue types
     * (a row per kind and type) and the difficulty counts.
     *
     * @param  array{kinds: array<string, array<string, mixed>>, violations: list<string>}  $before
     * @param  array{kinds: array<string, array<string, mixed>>, violations: list<string>}|null  $after
     */
    public static function markdown(array $before, ?array $after): string
    {
        $columns = $after === null ? [$before] : [$before, $after];
        $head = $after === null ? ['Before'] : ['Before', 'After'];
        $out = [];
        $kinds = array_values(array_unique([...self::KINDS, ...array_keys($before['kinds']), ...array_keys($after['kinds'] ?? [])]));

        $table = function (string $title, array $rows) use ($head, &$out): void {
            $out[] = "### $title\n";
            $out[] = '| | '.implode(' | ', $head).' |';
            $out[] = '|---|'.str_repeat('---:|', count($head));

            foreach ($rows as $label => $values) {
                $out[] = "| $label | ".implode(' | ', $values).' |';
            }

            $out[] = '';
        };

        $perKind = function (callable $read) use ($columns, $kinds): array {
            $rows = [];

            foreach ($kinds as $kind) {
                $rows[$kind] = array_map(fn (array $report): int => (int) $read($report['kinds'][$kind] ?? self::blank()), $columns);
            }

            $rows['total'] = array_map(fn (int $i): int => array_sum(array_column($rows, $i)), array_keys($columns));

            return $rows;
        };

        foreach (self::MEASURES as $measure => $title) {
            $table($title, $perKind(fn (array $row): int => $row[$measure]));
        }

        foreach ([1, 2, 3] as $level) {
            $table("Difficulty $level", $perKind(fn (array $row): int => $row['difficulty'][$level] ?? 0));
        }

        $rows = [];

        foreach ($kinds as $kind) {
            $types = array_unique([...array_keys($before['kinds'][$kind]['types'] ?? []), ...array_keys($after['kinds'][$kind]['types'] ?? [])]);
            sort($types);

            foreach ($types as $type) {
                $rows["$kind $type"] = array_map(fn (array $report): int => $report['kinds'][$kind]['types'][$type] ?? 0, $columns);
            }
        }

        $table('Clue types', $rows);

        return implode("\n", $out);
    }

    /** @return array<string, mixed> */
    private static function blank(): array
    {
        return [...array_fill_keys(array_keys(self::MEASURES), 0), 'difficulty' => [1 => 0, 2 => 0, 3 => 0], 'types' => []];
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $row  the counts of the item's kind
     * @param  list<string>  $violations
     */
    private static function audit(array $item, string $kind, int $maxPerType, array &$row, array &$violations): void
    {
        $label = (string) $item['key'];
        $steps = array_values($item['steps']);
        $keys = array_map(fn (array $step): array => self::keysOf($step, $kind), $steps);
        $report = function (string $rule, string $detail) use ($label, &$violations): void {
            $violations[] = "$label: $rule: $detail";
        };

        $row['puzzles']++;
        $level = (int) ($item['difficulty'] ?? 0);
        if (isset($row['difficulty'][$level])) {
            $row['difficulty'][$level]++;
        }

        if (isset($steps[0]) && in_array($steps[0]['type'], self::BARE_TYPES, true)) {
            $row['bare_first']++;
            $report('bare_first', "step 1 is {$steps[0]['type']}");
        }

        if (count($steps) !== 7) {
            $row['not_seven']++;
            $report('not_seven', count($steps).' steps');
        }

        $types = [];
        $places = 0;
        $badSource = false;

        foreach ($steps as $i => $step) {
            $types[$step['type']] = ($types[$step['type']] ?? 0) + 1;
            $row['types'][$step['type']] = ($row['types'][$step['type']] ?? 0) + 1;
            $places += in_array('place', $keys[$i], true) ? 1 : 0;

            if (count($step['sources'] ?? []) !== 1) {
                $badSource = true;
                $report('not_one_source', 'step '.($i + 1).' has '.count($step['sources'] ?? []).' sources');
            }

            if (preg_match('/^Wore number \d+ (?:for .+ )?at the .*FIFA World Cup$/u', (string) $step['text']) === 1) {
                $row['shirt_world_cup']++;
            }
        }

        $row['not_one_source'] += $badSource ? 1 : 0;

        if ($places > 1) {
            $row['locations']++;
            $report('locations', "$places location clues");
        }

        foreach ($types as $type => $uses) {
            if ($uses > $maxPerType) {
                $row['over_type']++;
                $report('over_type', "$uses clues of type $type, at most $maxPerType");

                break;
            }
        }

        for ($i = 0; $i < count($steps); $i++) {
            for ($j = $i + 1; $j < count($steps); $j++) {
                self::pair($steps, $keys, $i, $j, $row, $report);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @param  list<list<string>>  $keys
     * @param  array<string, mixed>  $row
     */
    private static function pair(array $steps, array $keys, int $i, int $j, array &$row, callable $report): void
    {
        $place = 'steps '.($i + 1).' and '.($j + 1);
        $fact = (string) ($steps[$i]['fact'] ?? '');

        if ($fact !== '' && $fact === ($steps[$j]['fact'] ?? null)) {
            $row['shared_fact']++;
            $report('shared_fact', "$place state $fact");
        }

        $shared = array_values(array_intersect($keys[$i], $keys[$j]));

        if ($shared === []) {
            return;
        }

        $row['shared_key']++;
        $report('shared_key', "$place share ".implode(', ', $shared));

        if (array_any($shared, fn (string $key): bool => str_starts_with($key, 'edition:'))) {
            $row['same_edition']++;
            $report('same_edition', "$place name the same edition");
        }

        if (array_any($shared, fn (string $key): bool => str_starts_with($key, 'entity:'))) {
            $row['same_entity']++;
            $report('same_entity', "$place name the same entity");
        }

        $smaller = count($keys[$i]) <=> count($keys[$j]);

        if ($smaller !== 0) {
            [$small, $large] = $smaller < 0 ? [$keys[$i], $keys[$j]] : [$keys[$j], $keys[$i]];

            if (array_diff($small, $large) === []) {
                $row['contained']++;
                $report('contained', "$place: the keys of one hold the other's");
            }
        }
    }
}
