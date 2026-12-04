<?php

namespace App\Content\Generation\Associations;

use App\Support\TextNormalizer;

/**
 * Whether a generated clue gives away an answer: the words, as TextNormalizer::norm() gives them, that a clue may not
 * share with its column's answer or with the final, whole or as a stem ("Ankara" for Ankaraspor). The exempt words say
 * nothing about either.
 */
final class WordFilter
{
    /** @var list<string> */
    public const array EXEMPT = [
        'ac', 'afc', 'and', 'at', 'born', 'cf', 'club', 'de', 'del', 'fc', 'football', 'for', 'in', 'la', 'le', 'national',
        'of', 'players', 'sc', 'team', 'the', 'who',
    ];

    /** A word this long that another one starts with is its stem; a shorter beginning is shared by chance. */
    private const int STEM_MIN = 5;

    /**
     * The words of every text without the exempt ones, as keys: look a word up with isset() (a number such as "1902"
     * becomes an integer key).
     *
     * @return array<string, true>
     */
    public static function words(string ...$texts): array
    {
        $words = [];
        foreach ($texts as $text) {
            foreach (self::split($text) as $word) {
                if (! in_array($word, self::EXEMPT, true)) {
                    $words[$word] = true;
                }
            }
        }

        return $words;
    }

    /** @param  array<string, true>  $words  the answer of words() */
    public static function clashes(string $clue, array $words): bool
    {
        foreach (self::split($clue) as $word) {
            if (isset($words[$word])) {
                return true;
            }
            if (in_array($word, self::EXEMPT, true)) {
                continue;
            }
            foreach ($words as $other => $unused) {
                if (self::isStem($word, (string) $other) || self::isStem((string) $other, $word)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isStem(string $stem, string $word): bool
    {
        return mb_strlen($stem) >= self::STEM_MIN && str_starts_with($word, $stem);
    }

    /** @return list<string> */
    private static function split(string $text): array
    {
        return preg_split('/ /', TextNormalizer::norm($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
