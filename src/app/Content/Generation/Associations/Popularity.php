<?php

namespace App\Content\Generation\Associations;

/** The difficulty of a generated puzzle from the Wikidata sitelink count of the least known entity it is about. */
final class Popularity
{
    /**
     * 1 (easy) at the first band or more, 2 (medium) at the second or more, else 3 (hard).
     *
     * @param  array{int, int}  $bands  the lowest count of difficulty 1 and of difficulty 2
     */
    public static function difficulty(int $lowest, array $bands): int
    {
        [$easy, $medium] = $bands;

        return match (true) {
            $lowest >= $easy => 1,
            $lowest >= $medium => 2,
            default => 3,
        };
    }
}
