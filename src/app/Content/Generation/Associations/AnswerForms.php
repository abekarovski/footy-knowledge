<?php

namespace App\Content\Generation\Associations;

use App\Support\TextNormalizer;

/**
 * The short forms of a generated column answer: a person's family name, a club or stadium name without its generic
 * words, and the short names of well known clubs and stadiums that no rule gives. The first two keep the original
 * spelling. Words are compared in their compact form, TextNormalizer::norm() with the spaces removed, so "F.C." is
 * "fc".
 */
final class AnswerForms
{
    /** @var list<string> words that say what a club or stadium is, never which one */
    public const array GENERIC = [
        'ac', 'acf', 'afc', 'arena', 'as', 'calcio', 'cd', 'cf', 'cfc', 'club', 'ec', 'estadio', 'fc', 'fk', 'football', 'futbol', 'futebol',
        'fussball', 'jk', 'park', 'rc', 'rcd', 'rsc', 'sc', 'sk', 'sl', 'ss', 'ssc', 'stade', 'stadio', 'stadion', 'stadium', 'sv', 'tsg', 'uc',
        'us', 'vfb', 'vfl',
    ];

    /**
     * What players call a well known club or stadium and no rule above gives, by QID. The catalogue holds only the name
     * of one that is not in the content pack, so "Inter" has to be written down.
     *
     * @var array<string, non-empty-list<string>>
     */
    public const array SHORT_NAMES = [
        'Q631' => ['Inter'],
        'Q704' => ['Lyon'],
        'Q1886' => ['Atalanta'],
        'Q6601875' => ['Fenerbahçe'],
        'Q8687' => ['Athletic Bilbao'],
        'Q8723' => ['Betis', 'Real Betis'],
        'Q8749' => ['Celta'],
        'Q8780' => ['Espanyol'],
        'Q11938' => ['PSV'],
        'Q15789' => ['Bayern'],
        'Q17479' => ['Flamengo'],
        'Q18656' => ['Man United', 'Man Utd'],
        'Q18716' => ['Newcastle'],
        'Q18741' => ['Tottenham', 'Spurs'],
        'Q18744' => ['West Brom'],
        'Q18747' => ['West Ham'],
        'Q19453' => ['Brighton'],
        'Q19473' => ['Huddersfield'],
        'Q19477' => ['Hull'],
        'Q19481' => ['Leicester'],
        'Q19500' => ['Wolves', 'Wolverhampton'],
        'Q22130' => ['Riazor'],
        'Q29108' => ['Zenit'],
        'Q32494' => ['Schalke'],
        'Q35933' => ['Corinthians'],
        'Q38245' => ['Frankfurt'],
        'Q41420' => ['Dortmund'],
        'Q50602' => ['Man City'],
        'Q51974' => ['Hamburg'],
        'Q51976' => ['Werder', 'Bremen'],
        'Q75729' => ['Sporting Lisbon'],
        'Q80958' => ['Botafogo'],
        'Q80964' => ['Palmeiras'],
        'Q101959' => ['Gladbach', 'Mönchengladbach'],
        'Q104761' => ['Leverkusen'],
        'Q104770' => ['Köln', 'Cologne'],
        'Q132885' => ['Marseille'],
        'Q134241' => ['Feyenoord'],
        'Q172476' => ['Bordeaux'],
        'Q172969' => ['Shakhtar'],
        'Q173009' => ['Red Star', 'Red Star Belgrade'],
        'Q207373' => ['Colo-Colo'],
        'Q364698' => ['Cercle Brugge'],
        'Q483020' => ['PSG'],
        'Q1128631' => ['Leeds'],
    ];

    /** @var list<string> */
    public const array PARTICLES = [
        'da', 'das', 'de', 'del', 'della', 'den', 'der', 'di', 'do', 'dos', 'du', 'la', 'le', 'ten', 'ter', 'van', 'von',
    ];

    /** @var list<string> words after a name that tell namesakes apart and are no family name */
    public const array SUFFIXES = ['jr', 'junior', 'sr', 'filho', 'neto', 'ii', 'iii'];

    /** A founding year at the end of a name ("Bologna F.C. 1909") says no more than a generic word. */
    private const string YEAR = '/^(?:18|19|20)\d\d$/';

    /**
     * The last word with the particles right before it ("van Persie"). Null for a name of fewer than two words and for
     * one that ends in a suffix ("Neymar Jr").
     */
    public static function familyName(string $name): ?string
    {
        $words = self::split($name);
        if (count($words) < 2 || self::isIn($words[count($words) - 1], self::SUFFIXES)) {
            return null;
        }

        $first = count($words) - 1;
        while ($first > 0 && self::isIn($words[$first - 1], self::PARTICLES)) {
            $first--;
        }

        return implode(' ', array_slice($words, $first));
    }

    /** @return list<string> the short names of the club or stadium with this QID, none for any other */
    public static function shortNames(string $qid): array
    {
        return self::SHORT_NAMES[$qid] ?? [];
    }

    /**
     * The name without its generic words and without a founding year at its end. A particle left at either end goes too when it stood next to a dropped word
     * ("Real Madrid Club de Fútbol" is "Real Madrid"); one that did not is part of the name ("Le Mans F.C." is "Le
     * Mans"). Null when the name has nothing to drop or nothing is left.
     */
    public static function withoutGeneric(string $name): ?string
    {
        $words = self::split($name);
        $dropped = array_map(fn (string $word) => self::isIn($word, self::GENERIC), $words);
        if ($words !== [] && preg_match(self::YEAR, $words[count($words) - 1]) === 1) {
            $dropped[count($words) - 1] = true;
        }
        if (! in_array(true, $dropped, true)) {
            return null;
        }

        $kept = array_keys($dropped, false, true);
        $orphaned = function (int $i) use ($words, &$dropped): bool {
            return self::isIn($words[$i], self::PARTICLES) && (($dropped[$i - 1] ?? false) || ($dropped[$i + 1] ?? false));
        };
        // A dropped particle counts as a dropped word for the next one, so a run such as "de la" goes as a whole.
        while ($kept !== [] && $orphaned($kept[0])) {
            $dropped[array_shift($kept)] = true;
        }
        while ($kept !== [] && $orphaned($kept[count($kept) - 1])) {
            $dropped[array_pop($kept)] = true;
        }

        return $kept === [] ? null : implode(' ', array_map(fn (int $i) => $words[$i], $kept));
    }

    /**
     * The name to show: the one without generic words when the entity has it as an alias, else the name itself.
     *
     * @param  list<string>  $aliases  as written or as norm() gives them
     */
    public static function display(string $name, array $aliases): string
    {
        $short = self::withoutGeneric($name);
        if ($short === null) {
            return $name;
        }

        return in_array(TextNormalizer::norm($short), array_map(TextNormalizer::norm(...), $aliases), true) ? $short : $name;
    }

    /** @return list<string> */
    private static function split(string $name): array
    {
        return preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** @param  list<string>  $list */
    private static function isIn(string $word, array $list): bool
    {
        return in_array(str_replace(' ', '', TextNormalizer::norm($word)), $list, true);
    }
}
