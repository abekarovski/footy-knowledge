<?php

namespace App\Content\Drafting;

/**
 * The GitHub datasets the drafting commands read, each at a pinned commit. Files are fetched from
 * raw.githubusercontent.com at that commit; a draft cites the GitHub permalink at the same commit.
 *
 * The SHAs are the default-branch heads of 2026-11-28 (checked with gh api repos/<repo>/commits/<sha>). Moving a pin
 * is a reviewed change: the cross-checks and the supported seasons below were checked against these commits.
 */
final class Datasets
{
    /** Fjelstul World Cup Database, GitHub copy (CC-BY-SA 4.0). Never the worldcups.ai download (CC-BY-NC-SA). */
    public const string FJELSTUL = 'jfjelstul/worldcup';

    /** International football results from 1872 (CC0-1.0). */
    public const string MARTJ42 = 'martj42/international_results';

    /** openfootball World Cup match data as JSON (CC0-1.0). */
    public const string OPENFOOTBALL_WORLDCUP = 'openfootball/worldcup.json';

    /** @var array<string, string> */
    public const array SHAS = [
        self::FJELSTUL => '35a8667f518b07469182ae16d35574dd0e7a00fb',
        self::MARTJ42 => 'ca84241bb3eed854a1956a2fab442fe4daad40dd',
        self::OPENFOOTBALL_WORLDCUP => '516d3825c3bd23fdc298c4014e84bde78f2d4965',
    ];

    public const string FJELSTUL_TOURNAMENTS = 'data-csv/tournaments.csv';

    public const string FJELSTUL_MATCHES = 'data-csv/matches.csv';

    public const string MARTJ42_RESULTS = 'results.csv';

    /** The attribution CC-BY-SA 4.0 requires, as the Fjelstul README asks for it. */
    public const string FJELSTUL_ATTRIBUTION = 'Fjelstul World Cup Database, © 2023 Joshua C. Fjelstul, Ph.D., CC-BY-SA 4.0 '
        .'(https://creativecommons.org/licenses/by-sa/4.0/legalcode), https://www.github.com/jfjelstul/worldcup; values read, not modified';

    /**
     * Men's World Cup years present in all three datasets at the pinned commits (Fjelstul tournaments.csv
     * "<year> FIFA Men's World Cup", openfootball <year>/worldcup.json, martj42 tournament "FIFA World Cup").
     *
     * @var list<int>
     */
    public const array MEN_WORLD_CUP_YEARS = [
        1930, 1934, 1938, 1950, 1954, 1958, 1962, 1966, 1970, 1974, 1978,
        1982, 1986, 1990, 1994, 1998, 2002, 2006, 2010, 2014, 2018, 2022,
    ];

    public static function rawUrl(string $repo, string $path): string
    {
        return 'https://raw.githubusercontent.com/'.$repo.'/'.self::SHAS[$repo].'/'.$path;
    }

    public static function permalink(string $repo, string $path): string
    {
        return 'https://github.com/'.$repo.'/blob/'.self::SHAS[$repo].'/'.$path;
    }
}
