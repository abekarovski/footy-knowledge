<?php

use App\Catalogue\Fetch\GithubFiles;
use App\Content\Drafting\Datasets;

/*
 * The pinned commits and the file lists. The lists were built from the repository trees at the pins
 * (gh api repos/<repo>/git/trees/<sha>?recursive=1); the counts below are those trees' counts.
 */

it('pins the five new openfootball repositories at the checked commits, the earlier pins unchanged', function () {
    expect(Datasets::SHAS)->toBe([
        'jfjelstul/worldcup' => '35a8667f518b07469182ae16d35574dd0e7a00fb',
        'martj42/international_results' => 'ca84241bb3eed854a1956a2fab442fe4daad40dd',
        'openfootball/worldcup.json' => '516d3825c3bd23fdc298c4014e84bde78f2d4965',
        'openfootball/football.json' => 'e6744429ee395bc86f247348c6184bb08d4eb361',
        'openfootball/england' => '9ee7a0c351805c99cc334478a9bf04b7d0432fec',
        'openfootball/worldcup' => '25260b1d629c74ade80b5724b0b7e21cd1104458',
        'openfootball/euro' => '88d150a6c8db43925ea327b87e990f653c999b11',
        'openfootball/champions-league' => 'abfaeddc2ee3d14f99ecc163c9ddb46cb4d67cef',
    ]);

    foreach (Datasets::SHAS as $sha) {
        expect($sha)->toMatch('/^[0-9a-f]{40}$/');
    }
});

it('lists the openfootball files: one source file per competition and season', function () {
    $files = GithubFiles::openfootball();

    $count = fn (string $competition, string $kind, ?string $repo = null) => count(array_filter(
        $files,
        fn (array $file) => $file['competition'] === $competition && $file['kind'] === $kind && ($repo === null || $file['repo'] === $repo),
    ));

    expect($files)->toHaveCount(220)
        ->and($count('premier_league', GithubFiles::FOOTBALL_JSON))->toBe(17)
        ->and($count('premier_league', GithubFiles::FOOTBALL_TXT, 'openfootball/england'))->toBe(18)
        ->and($count('bundesliga', GithubFiles::FOOTBALL_JSON))->toBe(17)
        ->and($count('la_liga', GithubFiles::FOOTBALL_JSON))->toBe(15)
        ->and($count('serie_a', GithubFiles::FOOTBALL_JSON))->toBe(14)
        ->and($count('ligue_1', GithubFiles::FOOTBALL_JSON))->toBe(13)
        ->and($count('champions_league', GithubFiles::FOOTBALL_JSON))->toBe(10)
        ->and($count('champions_league', GithubFiles::FOOTBALL_TXT))->toBe(5)
        ->and($count('euro', GithubFiles::FOOTBALL_TXT))->toBe(17)
        ->and($count('euro', GithubFiles::SQUADS))->toBe(48)
        ->and($count('world_cup', GithubFiles::WORLD_CUP_JSON))->toBe(23)
        ->and($count('world_cup', GithubFiles::SQUADS))->toBe(23);

    $keys = array_map(fn (array $file) => implode('|', [$file['competition'], $file['season'], $file['kind'], $file['path']]), $files);
    expect(array_unique($keys))->toHaveCount(count($files));

    // football.json when it has the season, else the Football.TXT repo: no (competition, season) twice for matches.
    $matchFiles = array_filter($files, fn (array $file) => in_array($file['kind'], [GithubFiles::FOOTBALL_JSON, GithubFiles::FOOTBALL_TXT, GithubFiles::WORLD_CUP_JSON], true));
    $seasons = array_map(fn (array $file) => $file['competition'].'|'.$file['season'], $matchFiles);
    expect(array_unique($seasons))->toHaveCount(count($matchFiles));
});

it('names the seasons football.json has and the ones the Football.TXT repos fill in', function () {
    $paths = fn (string $competition, string $kind) => array_values(array_map(
        fn (array $file) => $file['path'],
        array_filter(GithubFiles::openfootball(), fn (array $file) => $file['competition'] === $competition && $file['kind'] === $kind),
    ));

    $england = $paths('premier_league', GithubFiles::FOOTBALL_TXT);
    $json = $paths('premier_league', GithubFiles::FOOTBALL_JSON);
    $cl = $paths('champions_league', GithubFiles::FOOTBALL_TXT);

    expect($england[0])->toBe('archive/1990s/1992-93/1-premierleague.txt')
        ->and($england[7])->toBe('archive/1990s/1999-00/1-premierleague.txt')
        ->and($england[8])->toBe('2000-01/1-premierleague.txt')
        ->and($england[17])->toBe('2009-10/1-premierleague.txt')
        ->and($json[0])->toBe('2010-11/en.1.json')
        ->and($json[16])->toBe('2026-27/en.1.json')
        ->and($cl)->toBe(['2020-21/cl.txt', '2021-22/cl.txt', '2022-23/cl.txt', '2023-24/cl.txt', '2025-26/cl.txt'])
        ->and($paths('champions_league', GithubFiles::FOOTBALL_JSON))->toContain('2011-12/uefa.cl.json', '2024-25/uefa.cl.json')
        ->and($paths('world_cup', GithubFiles::WORLD_CUP_JSON)[0])->toBe('1930/worldcup-full.json')
        ->and($paths('world_cup', GithubFiles::SQUADS)[22])->toBe('more/2026_squads.txt')
        ->and($paths('euro', GithubFiles::FOOTBALL_TXT)[15])->toBe('2021--europe/euro.txt');
});

it('lists no World Cup that was not played', function () {
    expect(GithubFiles::worldCupYears())->toHaveCount(23)
        ->and(GithubFiles::worldCupYears())->not->toContain(1942, 1946)
        ->and(Datasets::MEN_WORLD_CUP_YEARS)->toBe(array_slice(GithubFiles::worldCupYears(), 0, 22));
});

it('marks the seasons still being played at the pins', function () {
    $inProgress = array_filter(GithubFiles::openfootball(), fn (array $file) => $file['in_progress']);

    expect(array_unique(array_column($inProgress, 'season')))->toBe(['2026-27'])
        ->and(array_unique(array_column($inProgress, 'competition')))->toEqualCanonicalizing(['premier_league', 'bundesliga', 'la_liga', 'serie_a', 'ligue_1']);
});

it('only reads repositories that are pinned', function () {
    foreach ([...GithubFiles::openfootball(), ...GithubFiles::martj42()] as $file) {
        expect(Datasets::SHAS)->toHaveKey($file['repo']);
    }
});

it('lists the four martj42 files', function () {
    expect(array_column(GithubFiles::martj42(), 'path'))->toBe(['results.csv', 'goalscorers.csv', 'shootouts.csv', 'former_names.csv'])
        ->and(array_unique(array_column(GithubFiles::martj42(), 'repo')))->toBe(['martj42/international_results']);
});

it('builds the ref of a line and of a JSON pointer', function () {
    $sha = Datasets::SHAS['openfootball/worldcup.json'];

    expect(GithubFiles::lineRef('martj42/international_results', 'ca84241bb3eed854a1956a2fab442fe4daad40dd', 'results.csv', 45728))
        ->toBe('martj42/international_results@ca84241bb3eed854a1956a2fab442fe4daad40dd:results.csv#L45728')
        ->and(GithubFiles::pointerRef('openfootball/worldcup.json', $sha, '2022/worldcup-full.json', ['matches', 3, 'goals1', 0]))
        ->toBe('openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:2022/worldcup-full.json#/matches/3/goals1/0');
});
