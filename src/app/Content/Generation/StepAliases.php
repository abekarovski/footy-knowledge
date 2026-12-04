<?php

namespace App\Content\Generation;

use App\Catalogue\Identity\NameForms;
use App\Support\TextNormalizer;

/**
 * The short forms of a name a generated Step by Step puzzle accepts, and the words of an answer a clue may not
 * contain. Words are compared as TextNormalizer::norm() gives them.
 */
final class StepAliases
{
    /** Nations (QIDs) whose names put the family name first: China, the Koreas, Vietnam, Taiwan, Hong Kong, Macau. */
    public const array FAMILY_FIRST = ['Q148', 'Q423', 'Q884', 'Q881', 'Q865', 'Q8646', 'Q14773'];

    /** Words after a family name that are not one. */
    private const array SUFFIXES = ['junior', 'jr', 'filho', 'neto', 'sobrinho'];

    /** Words that belong to the family name after them. */
    private const array FAMILY_PARTICLES = ['da', 'das', 'de', 'del', 'della', 'den', 'der', 'di', 'do', 'dos', 'du', 'la', 'le', 'ten', 'ter', 'van', 'von'];

    private const array CONNECTORS = ['a', 'an', 'and', 'at', 'by', 'for', 'from', 'in', 'of', 'on', 'the', 'to', 'with'];

    /** Particles and articles that say nothing about which answer is meant. */
    private const array PARTICLES = ['da', 'das', 'de', 'del', 'della', 'der', 'di', 'do', 'dos', 'du', 'e', 'el', 'i', 'la', 'las', 'le', 'les', 'los', 'van', 'von', 'y'];

    /** Words a club's short name drops besides NameForms::CLUB_FORMS, numbers and single letters. */
    private const array CLUB_WORDS = ['club', 'football', 'futbol', 'futebol', 'fussball', 'calcio', 'association'];

    private const array STADIUM_WORDS = ['stadium', 'stadion', 'stadio', 'estadio', 'estade', 'stade', 'arena', 'park', 'ground', 'field', 'national', 'nacional', 'olympic', 'olimpico', 'olympique', 'municipal'];

    private const array COMPETITIONS = [
        'Q19317' => ['World Cup'],
        'Q260858' => ['Euro', 'Euros', 'European Championship'],
        'Q18756' => ['Champions League', 'European Cup'],
        'Q9448' => ['English Premier League'],
        'Q324867' => ['LaLiga'],
    ];

    /**
     * The family name of a person: the first word where the family name comes first, else the last word with the
     * particles right before it, never the first word. Null for a name of one word.
     */
    public static function familyName(string $name, bool $familyFirst): ?string
    {
        $words = self::words($name);

        while ($words !== [] && in_array(TextNormalizer::norm($words[count($words) - 1]), self::SUFFIXES, true)) {
            array_pop($words);
        }

        if (count($words) < 2) {
            return null;
        }

        if ($familyFirst) {
            return $words[0];
        }

        $start = count($words) - 1;

        while ($start > 1 && in_array(mb_strtolower($words[$start - 1]), self::FAMILY_PARTICLES, true)) {
            $start--;
        }

        return implode(' ', array_slice($words, $start));
    }

    /** The first word of a person's name, or the words after it where the family name comes first. */
    public static function givenName(string $name, bool $familyFirst): ?string
    {
        $words = self::words($name);

        if (count($words) < 2) {
            return null;
        }

        return $familyFirst ? implode(' ', array_slice($words, 1)) : $words[0];
    }

    /**
     * A club's name without legal forms, numbers, initials and words such as "Football Club". Null when nothing is
     * dropped, under four letters are left or the rest names a nation.
     *
     * @param  list<string>  $nationNames
     */
    public static function clubShort(string $name, array $nationNames): ?string
    {
        $words = self::words($name);
        $kept = array_values(array_filter($words, fn (string $word): bool => ! self::isClubForm($word)));
        $kept = self::trimWords($kept, self::CONNECTORS);
        $short = implode(' ', $kept);

        if (count($kept) === count($words) || self::letters($short) < 4 || self::isNation($short, $nationNames)) {
            return null;
        }

        return $short;
    }

    /**
     * A stadium's name without the stadium words, connectors and particles at its ends ("Stade de France" is left
     * as "France"). Null unless two words or one of at least five letters are left and the rest names no nation.
     *
     * @param  list<string>  $nationNames
     */
    public static function stadiumShort(string $name, array $nationNames): ?string
    {
        $kept = self::trimWords(self::words($name), [...self::STADIUM_WORDS, ...self::CONNECTORS, ...self::PARTICLES]);
        $short = implode(' ', $kept);

        if ($kept === [] || (count($kept) === 1 && self::letters($short) < 5) || self::isNation($short, $nationNames)) {
            return null;
        }

        return $short;
    }

    /** @return list<string> the other names of a competition */
    public static function competition(string $qid): array
    {
        return self::COMPETITIONS[$qid] ?? [];
    }

    /**
     * The words of an answer's names that give it away: every word but connectors, particles, club legal forms,
     * "club", "football" and the stadium words.
     *
     * @param  list<string>  $texts
     * @return list<string> as norm() gives them, unique
     */
    public static function answerWords(array $texts): array
    {
        $exempt = [...self::CONNECTORS, ...self::PARTICLES, ...NameForms::CLUB_FORMS, 'club', 'football', ...self::STADIUM_WORDS];
        $words = [];

        foreach ($texts as $text) {
            array_push($words, ...array_diff(NameForms::tokens($text), $exempt));
        }

        return array_values(array_unique($words));
    }

    /** Whether every part of the word ("F.C." has two) is a legal form, a number, an initial or a club word. */
    private static function isClubForm(string $word): bool
    {
        $tokens = NameForms::tokens($word);

        foreach ($tokens as $token) {
            if (! (in_array($token, NameForms::CLUB_FORMS, true) || in_array($token, self::CLUB_WORDS, true) || ctype_digit($token) || mb_strlen($token) === 1)) {
                return false;
            }
        }

        return $tokens !== [];
    }

    /**
     * Drops the listed words, and words that are only punctuation, from both ends.
     *
     * @param  list<string>  $words
     * @param  list<string>  $drop
     * @return list<string>
     */
    private static function trimWords(array $words, array $drop): array
    {
        $drop = [...$drop, ''];

        while ($words !== [] && in_array(TextNormalizer::norm($words[0]), $drop, true)) {
            array_shift($words);
        }

        while ($words !== [] && in_array(TextNormalizer::norm($words[count($words) - 1]), $drop, true)) {
            array_pop($words);
        }

        return $words;
    }

    /** @param  list<string>  $nationNames */
    private static function isNation(string $name, array $nationNames): bool
    {
        return in_array(TextNormalizer::norm($name), array_map(TextNormalizer::norm(...), $nationNames), true);
    }

    private static function letters(string $text): int
    {
        return mb_strlen((string) preg_replace('/[^a-z]/', '', TextNormalizer::norm($text)));
    }

    /** @return list<string> */
    private static function words(string $name): array
    {
        return preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
