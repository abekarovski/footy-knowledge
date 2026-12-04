<?php

namespace App\Content\Generation;

use App\Puzzles\ConnectionsSchema;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * Packs pairs into puzzles in which no two pairs clash (Pair). Pure and deterministic: the same pairs, in any order,
 * and the same seed give the same puzzles.
 *
 * Each pass shuffles the pairs and puts every one into the first open puzzle it does not clash with, or opens a new
 * one. A full puzzle is kept unless an earlier one has the same pairs; the puzzles still open at the end of a pass are
 * dropped. A pair may so be in many puzzles, at most once in each.
 */
class PairComposer
{
    private const int MAX_PASSES = 50;

    /**
     * @param  list<Pair>  $pairs  each key once
     * @return list<list<Pair>> at most $target puzzles of $size pairs each, a puzzle's pairs sorted by key
     */
    public function compose(array $pairs, string $seed, int $target, int $size = ConnectionsSchema::PAIRS): array
    {
        usort($pairs, self::byKey(...));
        $randomizer = new Randomizer(new Xoshiro256StarStar(hash('sha256', $seed, true)));

        $puzzles = [];
        for ($pass = 0; $pass < self::MAX_PASSES && count($puzzles) < $target; $pass++) {
            /** @var list<array{pairs: list<Pair>, uses: array<string, true>, avoids: array<string, true>}> $open */
            $open = [];
            foreach ($randomizer->shuffleArray($pairs) as $pair) {
                $i = array_find_key($open, fn (array $puzzle) => ! self::clashes($pair, $puzzle['uses'], $puzzle['avoids']));
                if ($i === null) {
                    $i = count($open);
                    $open[] = ['pairs' => [], 'uses' => [], 'avoids' => []];
                }
                $open[$i]['pairs'][] = $pair;
                $open[$i]['uses'] += array_fill_keys($pair->uses, true);
                $open[$i]['avoids'] += array_fill_keys($pair->avoids, true);
                if (count($open[$i]['pairs']) < $size) {
                    continue;
                }

                $full = $open[$i]['pairs'];
                array_splice($open, $i, 1);
                usort($full, self::byKey(...));
                $puzzles[implode("\n", array_map(fn (Pair $p) => $p->key, $full))] ??= $full;
                if (count($puzzles) >= $target) {
                    break;
                }
            }
        }

        return array_values($puzzles);
    }

    private static function byKey(Pair $a, Pair $b): int
    {
        return strcmp($a->key, $b->key);
    }

    /**
     * Whether the pair clashes with a pair of a puzzle, given what that puzzle's pairs use and avoid.
     *
     * @param  array<string, true>  $uses
     * @param  array<string, true>  $avoids
     */
    private static function clashes(Pair $pair, array $uses, array $avoids): bool
    {
        return array_any($pair->uses, fn (string $use) => isset($uses[$use]) || isset($avoids[$use]))
            || array_any($pair->avoids, fn (string $avoid) => isset($uses[$avoid]));
    }
}
