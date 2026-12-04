<?php

namespace App\Content\Generation;

use InvalidArgumentException;

/**
 * The difficulty of a generated Quickfire question (database/content/README.md): a score from the question family,
 * the competition, the age and how well known its subject is (Wikidata sitelinks), cut into 1 (easy), 2 (medium) and
 * 3 (hard). Pure.
 */
final class QuickfireDifficulty
{
    /** The year ages are counted from. Fixed, so a rerun gives the same levels; raising it is a deliberate regeneration. */
    public const int REFERENCE_YEAR = 2026;

    private const array FAMILIES = ['winner' => 0, 'participant' => 1, 'shootout' => 1, 'result' => 2, 'scorer' => 2];

    /** World Cup, Premier League and Champions League; any other competition scores 1. */
    private const array WELL_KNOWN = ['Q19317', 'Q9448', 'Q18756'];

    /**
     * @param  int|null  $sitelinks  Wikidata sitelinks of the popularity item, null when there is no count
     *
     * @throws InvalidArgumentException for an unknown family
     */
    public static function score(string $family, string $competitionQid, int $year, ?int $sitelinks): int
    {
        $score = self::FAMILIES[$family] ?? throw new InvalidArgumentException("Unknown question family \"{$family}\".");
        $score += in_array($competitionQid, self::WELL_KNOWN, true) ? 0 : 1;

        $age = self::REFERENCE_YEAR - $year;
        $score += match (true) {
            $age > 30 => 2,
            $age > 8 => 1,
            default => 0,
        };

        return $score + match (true) {
            $sitelinks === null => 0,
            $sitelinks >= 100 => -1,
            $sitelinks >= 40 => 0,
            default => 1,
        };
    }

    /** 1 (easy) up to a score of 1, 2 (medium) for 2 and 3, 3 (hard) from 4. */
    public static function level(int $score): int
    {
        return match (true) {
            $score <= 1 => 1,
            $score <= 3 => 2,
            default => 3,
        };
    }
}
