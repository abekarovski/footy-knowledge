<?php

namespace App\Support;

use Normalizer;

/**
 * Port of the prototype's norm(): lowercase, Cyrillic to Latin, a few ligatures, accents and quotes stripped,
 * every other run of non [a-z0-9] characters collapsed to one space.
 */
final class TextNormalizer
{
    /** Cyrillic letters (U+0400..U+045F, lowercase) to Latin. Letters in that range missing here are dropped. */
    private const array CYRILLIC = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'ѓ' => 'g', 'д' => 'd', 'ђ' => 'dj', 'е' => 'e', 'ё' => 'e',
        'ж' => 'z', 'з' => 'z', 'ѕ' => 'dz', 'и' => 'i', 'й' => 'j', 'ј' => 'j', 'к' => 'k', 'ќ' => 'c', 'л' => 'l',
        'љ' => 'lj', 'м' => 'm', 'н' => 'n', 'њ' => 'nj', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't',
        'ћ' => 'c', 'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'c', 'ч' => 'c', 'џ' => 'dz', 'ш' => 's', 'щ' => 's',
        'ы' => 'y', 'э' => 'e', 'ю' => 'ju', 'я' => 'ja',
    ];

    public static function norm(?string $value): string
    {
        $s = mb_strtolower((string) $value, 'UTF-8');
        $s = (string) preg_replace_callback('/[\x{0400}-\x{045F}]/u', fn (array $m) => self::CYRILLIC[$m[0]] ?? '', $s);
        $s = strtr($s, ['đ' => 'dj', 'ß' => 'ss', 'æ' => 'ae', 'ø' => 'o', 'œ' => 'o', 'ł' => 'l']);
        $s = (string) Normalizer::normalize($s, Normalizer::FORM_D);
        $s = (string) preg_replace('/[\x{0300}-\x{036F}]/u', '', $s);
        $s = (string) preg_replace('/[\'’‘`´]/u', '', $s);
        $s = (string) preg_replace('/[^a-z0-9]+/u', ' ', $s);

        return mb_trim($s);
    }

    /**
     * The Longest Word form of a text: norm() uppercased with the spaces removed, or null unless it is 2 to 12
     * letters A-Z (a round has 12 letters, so longer words can never be made).
     */
    public static function lexiconWord(string $value): ?string
    {
        $word = mb_strtoupper(str_replace(' ', '', self::norm($value)));

        return preg_match('/^[A-Z]{2,12}$/', $word) === 1 ? $word : null;
    }
}
