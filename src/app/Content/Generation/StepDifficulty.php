<?php

namespace App\Content\Generation;

/** Popularity threshold and difficulty of a generated answer, both from its Wikidata sitelink count. */
final class StepDifficulty
{
    /** Whether the count reaches the threshold; an unknown count never does. */
    public static function eligible(?int $sitelinks, int $min): bool
    {
        return $sitelinks !== null && $sitelinks >= $min;
    }

    /**
     * 1 plus the number of tiers the count is below; an unknown count is below all of them.
     *
     * @param  list<int>  $tiers
     */
    public static function level(?int $sitelinks, array $tiers): int
    {
        return 1 + count(array_filter($tiers, fn (int $tier): bool => $sitelinks === null || $sitelinks < $tier));
    }
}
