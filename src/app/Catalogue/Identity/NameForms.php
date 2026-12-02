<?php

namespace App\Catalogue\Identity;

use App\Support\TextNormalizer;

/**
 * The forms a name is compared in, all built on TextNormalizer::norm(), which already maps hyphens to spaces and
 * drops apostrophes and accents: exact (norm), squashed (spaces removed, then ue, oe and ae folded to u, o and a),
 * tokens (for the subset test) and, for clubs, the form without a leading or trailing FC, AFC or CF token.
 */
final class NameForms
{
    /** Tokens a club name may start or end with that its other spelling does not carry. */
    public const array CLUB_AFFIXES = ['fc', 'afc', 'cf'];

    /** The legal-form and prefix tokens the loose club tiers ignore on both sides: "FK Kairat" is "FC Kairat". */
    public const array CLUB_FORMS = ['fc', 'afc', 'cf', 'fk', 'sk', 'sc', 'ac', 'as', 'ss', 'ssc', 'pfc', 'pae', 'sfp', 'cd', 'sd', 'ud', 'rc', 'rcd', 'us', 'usd', 'asd', 'ssd'];

    /** The words a national team's name adds to its country: "men's national football team", "official association football team". */
    private const string TEAM_PHRASE = '/\s+(?:(?:men|women)[\'\x{2019}]s\s+)?(?:national|official|autonomous|regional)\s+(?:(?:association\s+)?(?:football|soccer)\s+)?team$/iu';

    private const string COUNTRY_PREFIX = '/^(?:the|republic\s+of)\s+/iu';

    private const array FOLD = ['ue' => 'u', 'oe' => 'o', 'ae' => 'a'];

    public static function exact(string $name): string
    {
        return TextNormalizer::norm($name);
    }

    public static function squashed(string $name): string
    {
        return self::fold(str_replace(' ', '', TextNormalizer::norm($name)));
    }

    /** @return list<string> */
    public static function tokens(string $name): array
    {
        $norm = TextNormalizer::norm($name);

        return $norm === '' ? [] : explode(' ', $norm);
    }

    /** norm() without a leading or trailing FC, AFC or CF token; a name that is only such a token is kept. */
    public static function withoutClubAffix(string $name): string
    {
        $tokens = self::tokens($name);

        if (count($tokens) > 1 && in_array($tokens[0], self::CLUB_AFFIXES, true)) {
            array_shift($tokens);
        }

        if (count($tokens) > 1 && in_array($tokens[count($tokens) - 1], self::CLUB_AFFIXES, true)) {
            array_pop($tokens);
        }

        return implode(' ', $tokens);
    }

    /** The squashed form of withoutClubAffix(). */
    public static function squashedWithoutClubAffix(string $name): string
    {
        return self::fold(str_replace(' ', '', self::withoutClubAffix($name)));
    }

    /**
     * The forms a country is written in: the name of a national team or nation as it is, then the country it names
     * ("Algeria men's national football team", "Jersey official association football team" and "Ireland national
     * football team (1882-1950)" give "Algeria", "Jersey" and "Ireland"; a trailing range is dropped first), and last
     * that without a leading "the" or "Republic of" ("The Gambia" gives "Gambia", "Republic of Türkiye" gives
     * "Türkiye", "the USA" gives "USA"). Not for people or clubs.
     *
     * @return list<string> unique, the name itself first
     */
    public static function countryForms(string $name): array
    {
        $name = mb_trim($name);
        $forms = [$name];
        $core = (string) preg_replace('/\s*\([^)]*\)$/u', '', $name);
        $country = mb_trim((string) preg_replace(self::TEAM_PHRASE, '', $core));
        if ($country !== '' && $country !== $core) {
            $forms[] = $country;
        }

        $last = $forms[count($forms) - 1];
        $bare = mb_trim((string) preg_replace(self::COUNTRY_PREFIX, '', $last));
        if ($bare !== '' && $bare !== $last) {
            $forms[] = $bare;
        }

        return array_values(array_unique($forms));
    }

    /** Whether every token of the source is a token of the candidate (an empty source never is). */
    public static function isSubset(string $source, string $candidate): bool
    {
        $wanted = self::tokens($source);

        return $wanted !== [] && array_diff($wanted, self::tokens($candidate)) === [];
    }

    /**
     * Whether every token of the source, but the legal forms (FC, FK, SK, AC, AS, SS, PFC, ...), is a token of the
     * candidate or a prefix of one that is at least three characters long: "Bor. Mönchengladbach" is "Borussia Mönchengladbach", "Girondins Bordeaux" is
     * "FC Girondins de Bordeaux". For a small candidate set only.
     */
    public static function isAbbreviationOf(string $source, string $candidate): bool
    {
        $wanted = array_values(array_diff(array_map(fn (string $token): string => $token === 'utd' ? 'united' : $token, self::tokens($source)), self::CLUB_FORMS));
        $have = self::tokens($candidate);

        if ($wanted === []) {
            return false;
        }

        foreach ($wanted as $token) {
            if (in_array($token, $have, true)) {
                continue;
            }

            if (mb_strlen($token) < 3 || array_filter($have, fn (string $h): bool => str_starts_with($h, $token)) === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the source holds every token of the candidate name, but the legal forms ("Stade Rennais FC 1901" holds
     * "Stade Rennais", "SD Huesca" holds "Huesca"). A candidate that is one token under four characters never
     * matches. For a small candidate set only.
     */
    public static function containsName(string $source, string $candidate): bool
    {
        $have = array_values(array_diff(self::tokens($candidate), self::CLUB_FORMS));

        if ($have === [] || (count($have) === 1 && mb_strlen($have[0]) < 4)) {
            return false;
        }

        return array_diff($have, self::tokens($source)) === [];
    }

    private static function fold(string $squashed): string
    {
        return strtr($squashed, self::FOLD);
    }
}
