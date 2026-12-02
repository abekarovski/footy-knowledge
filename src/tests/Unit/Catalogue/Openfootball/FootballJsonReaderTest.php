<?php

use App\Catalogue\Fetch\Openfootball\FootballJsonReader;
use App\Content\Drafting\Datasets;

/*
 * FootballJsonReader on the recorded openfootball/football.json files of
 * tests/Fixtures/catalogue/openfootball/football.json (whole files, byte for byte, at the pinned commit).
 */

function footballJsonFixture(string $path): string
{
    return (string) file_get_contents(__DIR__.'/../../../Fixtures/catalogue/openfootball/football.json/'.$path);
}

/** @return list<array<string, mixed>> */
function premierLeague201516(): array
{
    return (new FootballJsonReader)->parse(
        footballJsonFixture('2015-16/en.1.json'), 'premier_league', '2015-16',
        Datasets::OPENFOOTBALL_FOOTBALL_JSON, Datasets::SHAS[Datasets::OPENFOOTBALL_FOOTBALL_JSON], '2015-16/en.1.json',
    );
}

it('reads the 380 matches of the 2015-16 Premier League with the club names as the file spells them', function () {
    $matches = premierLeague201516();

    expect($matches)->toHaveCount(380);

    $names = array_unique([...array_column($matches, 'home_name'), ...array_column($matches, 'away_name')]);
    expect($names)->toContain('Arsenal FC', 'Leicester City', 'Tottenham Hotspur', 'Aston Villa', 'Manchester United')
        ->and($names)->not->toContain('Arsenal')
        ->and($names)->toHaveCount(20);
});

it('gives the first match as a raw row with a JSON pointer ref at the full pinned SHA', function () {
    expect(premierLeague201516()[0])->toBe([
        'competition' => 'premier_league',
        'season' => '2015-16',
        'round' => 'Matchday 1',
        'date' => '2015-08-08',
        'home_name' => 'Manchester United',
        'away_name' => 'Tottenham Hotspur',
        'score' => [1, 0],
        'ht' => [1, 0],
        'et' => null,
        'pens' => null,
        'ref' => 'openfootball/football.json@e6744429ee395bc86f247348c6184bb08d4eb361:2015-16/en.1.json#/matches/0',
        'goals' => [],
        'home_country' => null,
        'away_country' => null,
    ]);
});

it('recomputes the 2015-16 table: Leicester City 81, Arsenal 71, Tottenham 70, Aston Villa 17', function () {
    $points = [];
    foreach (premierLeague201516() as $match) {
        [$home, $away] = $match['score'];
        $points[$match['home_name']] = ($points[$match['home_name']] ?? 0) + ($home > $away ? 3 : ($home === $away ? 1 : 0));
        $points[$match['away_name']] = ($points[$match['away_name']] ?? 0) + ($away > $home ? 3 : ($home === $away ? 1 : 0));
    }

    expect($points['Leicester City'])->toBe(81)
        ->and($points['Arsenal FC'])->toBe(71)
        ->and($points['Tottenham Hotspur'])->toBe(70)
        ->and($points['Aston Villa'])->toBe(17)
        ->and(array_search(max($points), $points, true))->toBe('Leicester City');
});

it('has a half-time score only where the file has one and every ref points at its own match', function () {
    $matches = premierLeague201516();

    expect(count(array_filter($matches, fn (array $match) => $match['ht'] === null)))->toBe(32);
    foreach ($matches as $index => $match) {
        expect($match['ref'])->toBe("openfootball/football.json@e6744429ee395bc86f247348c6184bb08d4eb361:2015-16/en.1.json#/matches/$index");
    }
});

it('reads extra time and the shootout of the 2015-16 Champions League and the country behind each club', function () {
    $matches = (new FootballJsonReader)->parse(
        footballJsonFixture('2015-16/uefa.cl.json'), 'champions_league', '2015-16',
        Datasets::OPENFOOTBALL_FOOTBALL_JSON, Datasets::SHAS[Datasets::OPENFOOTBALL_FOOTBALL_JSON], '2015-16/uefa.cl.json',
    );

    expect($matches)->toHaveCount(125);

    $first = $matches[0];
    expect($first['home_name'])->toBe('Real Madrid')
        ->and($first['home_country'])->toBe('ESP')
        ->and($first['away_name'])->toBe('Shakhtar Donetsk')
        ->and($first['away_country'])->toBe('UKR')
        ->and($first['score'])->toBe([4, 0])
        ->and($first['ht'])->toBe([1, 0])
        ->and($first['round'])->toBe('Group A');

    $byTie = [];
    foreach ($matches as $match) {
        $byTie[$match['home_name'].' v '.$match['away_name']] = $match;
    }
    // Round of 16, second leg: 0-0 after 90 and after extra time, 8-7 on penalties.
    expect($byTie['Atlético Madrid v PSV Eindhoven'])->toMatchArray(['score' => [0, 0], 'et' => [0, 0], 'pens' => [8, 7], 'ht' => null])
        // 2-2 after 90 minutes, 4-2 after extra time.
        ->and($byTie['Bayern München v Juventus'])->toMatchArray(['score' => [2, 2], 'ht' => [0, 2], 'et' => [4, 2], 'pens' => null])
        ->and($byTie['Real Madrid v Atlético Madrid'])->toMatchArray(['round' => 'Final', 'date' => '2016-05-28', 'score' => [1, 1], 'et' => [1, 1], 'pens' => [5, 3]]);
});

it('leaves out matches without a played score and says why', function () {
    $json = json_encode(['name' => 'x', 'matches' => [
        ['round' => 'Matchday 1', 'date' => '2025-08-16', 'team1' => 'Aston Villa FC', 'team2' => 'Newcastle United FC', 'score' => [0, 0]],
        ['round' => 'Matchday 2', 'date' => '2026-08-22', 'team1' => 'Fulham FC', 'team2' => 'Leeds United FC'],
        ['round' => 'Matchday 3', 'date' => '2026-08-23', 'team1' => 'Fulham FC', 'team2' => 'Leeds United FC', 'score' => []],
        ['round' => 'Matchday 28', 'date' => '2020-03-07', 'team1' => 'RC Strasbourg', 'team2' => 'Paris Saint-Germain', 'score' => [], 'status' => 'cancelled'],
        ['round' => 'Matchday 33', 'date' => '2017-04-16', 'team1' => 'SC Bastia', 'team2' => 'Olympique Lyonnais', 'score' => ['ft' => [0, 0]], 'status' => 'awarded'],
        ['round' => 'Matchday 4', 'date' => '2025-08-30', 'team1' => 'Chelsea FC', 'team2' => 'Fulham FC', 'score' => ['ft' => [2, 0], 'ht' => [1, 0]]],
    ]], JSON_THROW_ON_ERROR);
    $reader = new FootballJsonReader;
    $args = [$json, 'premier_league', '2025-26', 'openfootball/football.json', str_repeat('a', 40), '2025-26/en.1.json'];

    $matches = $reader->parse(...$args);

    expect($matches)->toHaveCount(2)
        ->and($matches[0]['score'])->toBe([0, 0])
        ->and($matches[0]['ht'])->toBeNull()
        ->and($matches[1]['ref'])->toBe('openfootball/football.json@'.str_repeat('a', 40).':2025-26/en.1.json#/matches/5')
        ->and($reader->skipped(...$args))->toBe([
            ['ref' => 'openfootball/football.json@'.str_repeat('a', 40).':2025-26/en.1.json#/matches/1', 'reason' => 'no score'],
            ['ref' => 'openfootball/football.json@'.str_repeat('a', 40).':2025-26/en.1.json#/matches/2', 'reason' => 'no score'],
            ['ref' => 'openfootball/football.json@'.str_repeat('a', 40).':2025-26/en.1.json#/matches/3', 'reason' => 'status cancelled'],
            ['ref' => 'openfootball/football.json@'.str_repeat('a', 40).':2025-26/en.1.json#/matches/4', 'reason' => 'status awarded'],
        ]);
});

it('refuses a file that is not a list of matches', function () {
    expect(fn () => (new FootballJsonReader)->parse('{"name": "x"}', 'premier_league', '2015-16', 'openfootball/football.json', str_repeat('a', 40), 'p'))
        ->toThrow(RuntimeException::class, 'no "matches" list');
});

/**
 * A 2019-20 league file as openfootball has it: the restart after the COVID-19 stop (June to July 2020) is dated one
 * year early from Matchday 32 on (the real file: 66 matches 2019-07-01 to 2019-07-26 in en.1.json).
 */
function restartJson(): string
{
    return json_encode(['name' => 'English Premier League 2019/20', 'matches' => [
        ['round' => 'Matchday 1', 'date' => '2019-08-09', 'team1' => 'Liverpool FC', 'team2' => 'Norwich City', 'score' => ['ft' => [4, 1], 'ht' => [4, 0]]],
        ['round' => 'Matchday 29', 'date' => '2020-03-07', 'team1' => 'Arsenal FC', 'team2' => 'West Ham United', 'score' => ['ft' => [1, 0], 'ht' => [0, 0]]],
        ['round' => 'Matchday 31', 'date' => '2020-06-30', 'team1' => 'Aston Villa', 'team2' => 'Crystal Palace', 'score' => ['ft' => [2, 1], 'ht' => [1, 0]]],
        ['round' => 'Matchday 32', 'date' => '2019-07-01', 'team1' => 'Arsenal FC', 'team2' => 'Norwich City', 'score' => ['ft' => [4, 0], 'ht' => [2, 0]]],
        ['round' => 'Matchday 38', 'date' => '2019-07-26', 'team1' => 'Norwich City', 'team2' => 'Manchester City', 'score' => ['ft' => [0, 5], 'ht' => [0, 3]]],
    ]], JSON_THROW_ON_ERROR);
}

it('moves a date that falls over a month before the first match of the season one year on and reports it as a source error', function () {
    $reader = new FootballJsonReader;
    $args = [restartJson(), 'premier_league', '2019-20', Datasets::OPENFOOTBALL_FOOTBALL_JSON, Datasets::SHAS[Datasets::OPENFOOTBALL_FOOTBALL_JSON], '2019-20/en.1.json'];

    $dates = array_column($reader->parse(...$args), 'date');
    $corrected = $reader->corrected(...$args);

    expect($dates)->toBe(['2019-08-09', '2020-03-07', '2020-06-30', '2020-07-01', '2020-07-26'])
        ->and($corrected)->toHaveCount(2)
        ->and($corrected[0]['ref'])->toBe('openfootball/football.json@e6744429ee395bc86f247348c6184bb08d4eb361:2019-20/en.1.json#/matches/3')
        ->and($corrected[0]['from'])->toBe('2019-07-01')
        ->and($corrected[0]['to'])->toBe('2020-07-01');
});

it('moves a Feb 29 one year on to Feb 28 of a year without one, never over into March, and reports it', function () {
    $json = json_encode(['matches' => [
        ['round' => 'Matchday 1', 'date' => '2024-08-17', 'team1' => 'Arsenal FC', 'team2' => 'Chelsea FC', 'score' => ['ft' => [1, 0], 'ht' => [0, 0]]],
        ['round' => 'Matchday 19', 'date' => '2024-12-20', 'team1' => 'Chelsea FC', 'team2' => 'Arsenal FC', 'score' => ['ft' => [0, 0], 'ht' => [0, 0]]],
        ['round' => 'Matchday 26', 'date' => '2024-02-29', 'team1' => 'Arsenal FC', 'team2' => 'Everton FC', 'score' => ['ft' => [2, 0], 'ht' => [1, 0]]],
    ]], JSON_THROW_ON_ERROR);
    $reader = new FootballJsonReader;
    $args = [$json, 'premier_league', '2024-25', Datasets::OPENFOOTBALL_FOOTBALL_JSON, Datasets::SHAS[Datasets::OPENFOOTBALL_FOOTBALL_JSON], '2024-25/en.1.json'];

    expect(array_column($reader->parse(...$args), 'date'))->toBe(['2024-08-17', '2024-12-20', '2025-02-28'])
        ->and(array_map(fn (array $row) => [$row['from'], $row['to']], $reader->corrected(...$args)))->toBe([['2024-02-29', '2025-02-28']]);
});

it('leaves a date alone that is only days before the first match, as in a Champions League group listing', function () {
    $json = json_encode(['matches' => [
        ['round' => 'Group A', 'date' => '2019-09-18', 'team1' => 'Club Brugge (BEL)', 'team2' => 'Galatasaray (TUR)', 'score' => ['ft' => [0, 0], 'ht' => [0, 0]]],
        ['round' => 'Group E', 'date' => '2019-09-17', 'team1' => 'Liverpool FC (ENG)', 'team2' => 'Napoli (ITA)', 'score' => ['ft' => [0, 1], 'ht' => [0, 0]]],
        ['round' => 'Group E', 'date' => '2019-12-10', 'team1' => 'Napoli (ITA)', 'team2' => 'Genk (BEL)', 'score' => ['ft' => [4, 0], 'ht' => [2, 0]]],
    ]], JSON_THROW_ON_ERROR);
    $reader = new FootballJsonReader;
    $args = [$json, 'champions_league', '2019-20', Datasets::OPENFOOTBALL_FOOTBALL_JSON, Datasets::SHAS[Datasets::OPENFOOTBALL_FOOTBALL_JSON], '2019-20/uefa.cl.json'];

    expect(array_column($reader->parse(...$args), 'date'))->toBe(['2019-09-18', '2019-09-17', '2019-12-10'])
        ->and($reader->corrected(...$args))->toBe([]);
});
