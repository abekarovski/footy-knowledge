<?php

namespace App\Catalogue\Fetch;

use App\Content\Drafting\Datasets;

/**
 * The files the openfootball and martj42 fetches read, at the commits pinned in Datasets::SHAS, and the `ref` of a
 * fact read from one of them. The lists come from the repository trees at those commits
 * (gh api repos/<repo>/git/trees/<sha>?recursive=1), not from patterns: moving a pin means checking them again.
 *
 * One source file per (competition, season): football.json when it has the season, else the Football.TXT repo.
 * A World Cup season is read from `worldcup-full.json` only: it has the goals of every edition, the plain
 * `worldcup.json` of some years only.
 */
final class GithubFiles
{
    /** A football.json season file: `<season>/<league>.json`. */
    public const string FOOTBALL_JSON = 'football_json';

    /** A Football.TXT season file with matches (england, euro, champions-league). */
    public const string FOOTBALL_TXT = 'football_txt';

    /** A worldcup.json `<year>/worldcup-full.json`. */
    public const string WORLD_CUP_JSON = 'world_cup_json';

    /** A squads file: all teams of a World Cup in one, one team of a Euro per file. */
    public const string SQUADS = 'squads';

    public const string MARTJ42_RESULTS = 'martj42_results';

    public const string MARTJ42_GOALS = 'martj42_goals';

    public const string MARTJ42_SHOOTOUTS = 'martj42_shootouts';

    public const string MARTJ42_FORMER_NAMES = 'martj42_former_names';

    /** The league file of each competition in football.json, with the first and last season it has at the pin. */
    private const array FOOTBALL_JSON_LEAGUES = [
        'premier_league' => ['en.1', 2010, 2026],
        'bundesliga' => ['de.1', 2010, 2026],
        'la_liga' => ['es.1', 2012, 2026],
        'serie_a' => ['it.1', 2013, 2026],
        'ligue_1' => ['fr.1', 2014, 2026],
    ];

    /** The Champions League seasons football.json has (`uefa.cl.json`); champions-league has the others. */
    private const array FOOTBALL_JSON_CHAMPIONS_LEAGUE = [
        '2011-12', '2012-13', '2013-14', '2014-15', '2015-16', '2016-17', '2017-18', '2018-19', '2019-20', '2024-25',
    ];

    /** The Champions League seasons only the champions-league repo has (`<season>/cl.txt`). */
    private const array CHAMPIONS_LEAGUE_TXT = ['2020-21', '2021-22', '2022-23', '2023-24', '2025-26'];

    /** Euro year => the repo's `<year>--<host>` folder. 2028 exists in the tree and has no matches yet. */
    private const array EURO_FOLDERS = [
        1960 => 'france', 1964 => 'spain', 1968 => 'italy', 1972 => 'belgium', 1976 => 'yugoslavia',
        1980 => 'italy', 1984 => 'france', 1988 => 'west-germany', 1992 => 'sweden', 1996 => 'england',
        2000 => 'belgium-netherlands', 2004 => 'portugal', 2008 => 'austria-switzerland', 2012 => 'poland-ukraine',
        2016 => 'france', 2021 => 'europe', 2024 => 'germany',
    ];

    /** The Euros that have squads, with the team files of `<year>--<host>/squads/<team>.txt`. */
    private const array EURO_SQUADS = [
        2021 => [
            'austria', 'belgium', 'croatia', 'czech-republic', 'denmark', 'england', 'finland', 'france', 'germany',
            'hungary', 'italy', 'netherlands', 'north-macedonia', 'poland', 'portugal', 'russia', 'scotland',
            'slovakia', 'spain', 'sweden', 'switzerland', 'turkey', 'ukraine', 'wales',
        ],
        2024 => [
            'albania', 'austria', 'belgium', 'croatia', 'czech-republic', 'denmark', 'england', 'france', 'georgia',
            'germany', 'hungary', 'italy', 'netherlands', 'poland', 'portugal', 'romania', 'scotland', 'serbia',
            'slovakia', 'slovenia', 'spain', 'switzerland', 'turkey', 'ukraine',
        ],
    ];

    /** The first season of a league file that is not finished at the pins (2026-11-29). */
    private const string IN_PROGRESS_FROM = '2026-27';

    /**
     * Every openfootball file, ordered by competition and season.
     *
     * `in_progress` is true for a season that was still being played at the pin: its unplayed matches have no score
     * and the readers leave them out.
     *
     * @return list<array{repo: string, path: string, competition: string, season: string, kind: string, in_progress: bool}>
     */
    public static function openfootball(): array
    {
        $files = [];

        foreach (self::FOOTBALL_JSON_LEAGUES as $competition => [$league, $first, $last]) {
            foreach (self::splitSeasons($first, $last) as $season) {
                $files[] = self::file(Datasets::OPENFOOTBALL_FOOTBALL_JSON, "$season/$league.json", $competition, $season, self::FOOTBALL_JSON);
            }
        }

        foreach (self::FOOTBALL_JSON_CHAMPIONS_LEAGUE as $season) {
            $files[] = self::file(Datasets::OPENFOOTBALL_FOOTBALL_JSON, "$season/uefa.cl.json", 'champions_league', $season, self::FOOTBALL_JSON);
        }

        foreach (self::CHAMPIONS_LEAGUE_TXT as $season) {
            $files[] = self::file(Datasets::OPENFOOTBALL_CHAMPIONS_LEAGUE, "$season/cl.txt", 'champions_league', $season, self::FOOTBALL_TXT);
        }

        foreach (self::splitSeasons(1992, 2009) as $season) {
            $folder = $season < '2000-01' ? "archive/1990s/$season" : $season;
            $files[] = self::file(Datasets::OPENFOOTBALL_ENGLAND, "$folder/1-premierleague.txt", 'premier_league', $season, self::FOOTBALL_TXT);
        }

        foreach (self::EURO_FOLDERS as $year => $host) {
            $files[] = self::file(Datasets::OPENFOOTBALL_EURO, "$year--$host/euro.txt", 'euro', (string) $year, self::FOOTBALL_TXT);
        }

        foreach (self::EURO_SQUADS as $year => $teams) {
            foreach ($teams as $team) {
                $files[] = self::file(Datasets::OPENFOOTBALL_EURO, "$year--".self::EURO_FOLDERS[$year]."/squads/$team.txt", 'euro', (string) $year, self::SQUADS);
            }
        }

        foreach (self::worldCupYears() as $year) {
            $files[] = self::file(Datasets::OPENFOOTBALL_WORLDCUP, "$year/worldcup-full.json", 'world_cup', (string) $year, self::WORLD_CUP_JSON);
            $files[] = self::file(Datasets::OPENFOOTBALL_WORLDCUP_TXT, "more/{$year}_squads.txt", 'world_cup', (string) $year, self::SQUADS);
        }

        return $files;
    }

    /**
     * The four martj42 files. They hold every competition and season; `competition` and `season` are null.
     *
     * @return list<array{repo: string, path: string, competition: null, season: null, kind: string, in_progress: bool}>
     */
    public static function martj42(): array
    {
        return array_map(
            fn (array $file) => ['repo' => Datasets::MARTJ42, 'path' => $file[0], 'competition' => null, 'season' => null, 'kind' => $file[1], 'in_progress' => false],
            [
                ['results.csv', self::MARTJ42_RESULTS],
                ['goalscorers.csv', self::MARTJ42_GOALS],
                ['shootouts.csv', self::MARTJ42_SHOOTOUTS],
                ['former_names.csv', self::MARTJ42_FORMER_NAMES],
            ],
        );
    }

    /**
     * The men's World Cup years at the pinned commits: every edition played from 1930 to 2022 and 2026.
     *
     * @return list<int>
     */
    public static function worldCupYears(): array
    {
        return [...range(1930, 1938, 4), ...range(1950, 2022, 4), 2026];
    }

    /** `<repo>@<sha>:<path>#L<line>`: a fact read from a line of a text file (line 1 is the first line). */
    public static function lineRef(string $repo, string $sha, string $path, int $line): string
    {
        return "$repo@$sha:$path#L$line";
    }

    /**
     * `<repo>@<sha>:<path>#/<json pointer>`: a fact read from a JSON file, e.g. `matches/3/goals1/0`.
     *
     * @param  list<int|string>  $pointer
     */
    public static function pointerRef(string $repo, string $sha, string $path, array $pointer): string
    {
        return "$repo@$sha:$path#/".implode('/', array_map(fn (int|string $part) => str_replace(['~', '/'], ['~0', '~1'], (string) $part), $pointer));
    }

    /**
     * The split seasons whose first year runs from `$first` to `$last`: "2010-11" to "2026-27".
     *
     * @return list<string>
     */
    private static function splitSeasons(int $first, int $last): array
    {
        return array_map(fn (int $year) => sprintf('%d-%02d', $year, ($year + 1) % 100), range($first, $last));
    }

    /** @return array{repo: string, path: string, competition: string, season: string, kind: string, in_progress: bool} */
    private static function file(string $repo, string $path, string $competition, string $season, string $kind): array
    {
        return [
            'repo' => $repo,
            'path' => $path,
            'competition' => $competition,
            'season' => $season,
            'kind' => $kind,
            'in_progress' => $kind === self::FOOTBALL_JSON && $season >= self::IN_PROGRESS_FROM,
        ];
    }
}
