<?php

namespace App\Catalogue;

use InvalidArgumentException;

/** A season as the catalogue writes it: a calendar year ("2022") or a split season ("2022-23", "1999-00"). */
final class Season
{
    /**
     * The first and the last calendar year of the season.
     *
     * @return array{int, int}
     *
     * @throws InvalidArgumentException when the season is neither "YYYY" nor "YYYY-YY" with consecutive years
     */
    public static function years(string $season): array
    {
        if (preg_match('/^(\d{4})(?:-(\d{2}))?$/D', $season, $match) !== 1) {
            throw new InvalidArgumentException("The season \"$season\" is neither YYYY nor YYYY-YY.");
        }

        $first = (int) $match[1];
        if (! isset($match[2])) {
            return [$first, $first];
        }
        if ((int) $match[2] !== ($first + 1) % 100) {
            throw new InvalidArgumentException("The season \"$season\" does not end the year after it starts.");
        }

        return [$first, $first + 1];
    }
}
