<?php

namespace App\Content\Generation;

/**
 * The difficulty of a generated puzzle, 1 (easiest) to 5, from the popularity of its pairs (Wikidata sitelink
 * counts): the 4th lowest pair score against four descending tiers. Raising any score never raises the difficulty.
 */
final class Difficulty
{
    /** The pair, from the least popular, that decides: up to three obscure pairs can be worked out from the rest. */
    private const int DECIDING = 4;

    /**
     * @param  list<int>  $scores  one per pair, at least DECIDING
     * @param  list<int>  $tiers  the lowest deciding score of the difficulties 1, 2, 3 and 4, descending
     */
    public static function of(array $scores, array $tiers): int
    {
        sort($scores);
        $score = $scores[self::DECIDING - 1];
        foreach ($tiers as $i => $tier) {
            if ($score >= $tier) {
                return $i + 1;
            }
        }

        return count($tiers) + 1;
    }
}
