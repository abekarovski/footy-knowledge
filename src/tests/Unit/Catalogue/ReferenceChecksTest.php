<?php

use App\Catalogue\Checks\CheckResult;
use App\Catalogue\Checks\ReferenceChecks;
use App\Catalogue\Reconciler;

/*
 * ReferenceChecks on small inline rows: the league table and the 2015-16 Premier League check, and the World Cup
 * 2022 goal check. The recorded fixtures are exercised by the fetch tests.
 */

/** @return array<string, mixed> */
function checkRawMatch(string $home, string $away, ?array $score): array
{
    return ['competition' => 'premier_league', 'season' => '2015-16', 'round' => '1', 'date' => '2015-08-08', 'home_name' => $home, 'away_name' => $away, 'score' => $score, 'ht' => null, 'et' => null, 'pens' => null, 'ref' => 'x', 'goals' => []];
}

/**
 * Leicester City 81, Arsenal FC 71, Tottenham Hotspur 70, Aston Villa 17 from wins and draws against fillers.
 *
 * @param  array<string, int>  $points
 * @return list<array<string, mixed>>
 */
function checkSeason(array $points): array
{
    $matches = [];

    foreach ($points as $team => $total) {
        for ($i = 0; $i < intdiv($total, 3); $i++) {
            $matches[] = checkRawMatch($team, 'Filler FC', [1, 0]);
        }

        for ($i = 0; $i < $total % 3; $i++) {
            $matches[] = checkRawMatch('Filler FC', $team, [0, 0]);
        }
    }

    return $matches;
}

it('computes the league table from the matches by source team name', function () {
    $table = ReferenceChecks::leagueTable([
        checkRawMatch('A', 'B', [2, 1]),
        checkRawMatch('B', 'A', [1, 1]),
        checkRawMatch('C', 'A', [0, 3]),
        checkRawMatch('A', 'C', null),
    ]);

    expect($table)->toBe([
        ['team' => 'A', 'played' => 3, 'won' => 2, 'drawn' => 1, 'lost' => 0, 'goals_for' => 6, 'goals_against' => 2, 'points' => 7],
        ['team' => 'B', 'played' => 2, 'won' => 0, 'drawn' => 1, 'lost' => 1, 'goals_for' => 2, 'goals_against' => 3, 'points' => 1],
        ['team' => 'C', 'played' => 1, 'won' => 0, 'drawn' => 0, 'lost' => 1, 'goals_for' => 0, 'goals_against' => 3, 'points' => 0],
    ]);
});

it('ranks teams level on points by their head-to-head matches first when the league says so', function () {
    // Real Madrid and Barcelona 2006-07: 7 points each, Barcelona +9 and Real Madrid +1 overall, Real Madrid 1-0 and 1-1.
    $matches = [
        checkRawMatch('Real Madrid', 'Barcelona', [1, 0]), checkRawMatch('Barcelona', 'Real Madrid', [1, 1]),
        checkRawMatch('Barcelona', 'Sevilla', [5, 0]), checkRawMatch('Sevilla', 'Barcelona', [0, 5]),
        checkRawMatch('Sevilla', 'Real Madrid', [0, 1]), checkRawMatch('Real Madrid', 'Sevilla', [0, 1]),
    ];

    $overall = ReferenceChecks::leagueTable($matches);
    $headToHead = ReferenceChecks::leagueTable($matches, ReferenceChecks::HEAD_TO_HEAD);

    expect(array_column($overall, 'team'))->toBe(['Barcelona', 'Real Madrid', 'Sevilla'])
        ->and(array_column($headToHead, 'team'))->toBe(['Real Madrid', 'Barcelona', 'Sevilla'])
        ->and(array_column($headToHead, 'points'))->toBe([7, 7, 3])
        ->and(ReferenceChecks::tieBreakOf('la_liga'))->toBe(ReferenceChecks::HEAD_TO_HEAD)
        ->and(ReferenceChecks::tieBreakOf('serie_a'))->toBe(ReferenceChecks::HEAD_TO_HEAD)
        ->and(ReferenceChecks::tieBreakOf('premier_league'))->toBe(ReferenceChecks::GOAL_DIFFERENCE)
        ->and(ReferenceChecks::tieBreakOf('bundesliga'))->toBe(ReferenceChecks::GOAL_DIFFERENCE)
        ->and(ReferenceChecks::tieBreakOf('ligue_1'))->toBe(ReferenceChecks::GOAL_DIFFERENCE);
});

it('falls back from level head-to-head matches to the overall goal difference and goals scored, and marks teams nothing separates', function () {
    // A and B draw twice (level head-to-head): B's overall goal difference decides. C and D are level on everything.
    $matches = [
        checkRawMatch('A', 'B', [1, 1]), checkRawMatch('B', 'A', [1, 1]),
        checkRawMatch('B', 'X', [3, 0]), checkRawMatch('X', 'B', [0, 0]), checkRawMatch('A', 'X', [1, 0]), checkRawMatch('X', 'A', [1, 1]),
        checkRawMatch('C', 'D', [0, 0]), checkRawMatch('D', 'C', [0, 0]),
    ];

    $standings = ReferenceChecks::leagueStandings($matches, ReferenceChecks::HEAD_TO_HEAD);

    expect(array_column($standings, 'team'))->toBe(['B', 'A', 'C', 'D', 'X'])
        ->and(array_column($standings, 'tied'))->toBe([false, false, true, true, false]);
});

it('uses the matches among every team level on points: their points, then their goal difference', function () {
    // A, B and C finish on 8 points and 5 head-to-head points each; head-to-head goal difference B +1, A 0, C -1,
    // overall goal difference C +3, B +1, A 0. Z wins all its matches against them with 9 points.
    $matches = [
        checkRawMatch('A', 'B', [1, 0]), checkRawMatch('B', 'A', [0, 0]),
        checkRawMatch('B', 'C', [2, 0]), checkRawMatch('C', 'B', [0, 0]),
        checkRawMatch('C', 'A', [1, 0]), checkRawMatch('A', 'C', [0, 0]),
        checkRawMatch('A', 'Z', [1, 0]), checkRawMatch('Z', 'A', [1, 0]),
        checkRawMatch('B', 'Z', [1, 0]), checkRawMatch('Z', 'B', [1, 0]),
        checkRawMatch('C', 'Z', [5, 0]), checkRawMatch('Z', 'C', [1, 0]),
    ];

    $overall = ReferenceChecks::leagueTable($matches);
    $headToHead = ReferenceChecks::leagueTable($matches, ReferenceChecks::HEAD_TO_HEAD);

    expect(array_column($headToHead, 'points'))->toBe([9, 8, 8, 8])
        ->and(array_column($headToHead, 'team'))->toBe(['Z', 'B', 'A', 'C'])
        ->and(array_column($overall, 'team'))->toBe(['Z', 'C', 'B', 'A']);
});

it('marks the teams level on points at a play-off place as tied', function () {
    $matches = [
        checkRawMatch('Real Madrid', 'Barcelona', [1, 0]), checkRawMatch('Barcelona', 'Real Madrid', [1, 1]),
        checkRawMatch('Barcelona', 'Sevilla', [5, 0]), checkRawMatch('Sevilla', 'Barcelona', [0, 5]),
        checkRawMatch('Sevilla', 'Real Madrid', [0, 1]), checkRawMatch('Real Madrid', 'Sevilla', [0, 1]),
    ];
    $tied = fn (array $places) => array_column(ReferenceChecks::leagueStandings($matches, ReferenceChecks::HEAD_TO_HEAD, $places), 'tied', 'team');

    expect($tied([]))->toBe(['Real Madrid' => false, 'Barcelona' => false, 'Sevilla' => false])
        ->and($tied([1]))->toBe(['Real Madrid' => true, 'Barcelona' => true, 'Sevilla' => false])
        ->and($tied([2]))->toBe(['Real Madrid' => true, 'Barcelona' => true, 'Sevilla' => false])
        ->and($tied([3]))->toBe(['Real Madrid' => false, 'Barcelona' => false, 'Sevilla' => false]);
});

it('passes the 2015-16 Premier League check with the four expected points', function () {
    $result = ReferenceChecks::premierLeague201516(checkSeason(['Leicester City' => 81, 'Arsenal FC' => 71, 'Tottenham Hotspur' => 70, 'Aston Villa' => 17]));

    expect($result)->toBeInstanceOf(CheckResult::class)
        ->and($result->passed)->toBeTrue()
        ->and($result->lines)->toBe([
            '2015-16 Premier League table: ok',
            '  Leicester City: 81 (expected 81)',
            '  Arsenal FC: 71 (expected 71)',
            '  Tottenham Hotspur: 70 (expected 70)',
            '  Aston Villa: 17 (expected 17)',
        ])
        ->and($result->values)->toBe(['Leicester City' => 81, 'Arsenal FC' => 71, 'Tottenham Hotspur' => 70, 'Aston Villa' => 17]);
});

it('fails the 2015-16 check with the difference when one result is altered or a team is missing', function () {
    $matches = checkSeason(['Leicester City' => 81, 'Arsenal FC' => 71, 'Tottenham Hotspur' => 70, 'Aston Villa' => 17]);
    $matches[0] = checkRawMatch('Leicester City', 'Filler FC', [0, 0]);

    $altered = ReferenceChecks::premierLeague201516($matches);
    $missing = ReferenceChecks::premierLeague201516(checkSeason(['Leicester City' => 81, 'Arsenal FC' => 71, 'Tottenham Hotspur' => 70]));

    expect($altered->passed)->toBeFalse()
        ->and($altered->lines[0])->toBe('2015-16 Premier League table: FAILED')
        ->and($altered->lines[1])->toBe('  Leicester City: 79 (expected 81)')
        ->and($altered->values['Leicester City'])->toBe(79)
        ->and($missing->passed)->toBeFalse()
        ->and($missing->lines[4])->toBe('  Aston Villa: missing (expected 17)')
        ->and($missing->values['Aston Villa'])->toBeNull();
});

/**
 * One World Cup 2022 match per ten goals in both sources: every goal agrees unless a test changes it.
 *
 * @return array{open: list<array<string, mixed>>, openGoals: list<array<string, mixed>>, martj: list<array<string, mixed>>, martjGoals: list<array<string, mixed>>}
 */
function checkWorldCup(int $goals = 172): array
{
    $open = [];
    $openGoals = [];
    $martj = [];
    $martjGoals = [];

    for ($i = 0; $i < $goals; $i++) {
        $match = intdiv($i, 10);

        if ($i % 10 === 0) {
            $open[] = ['competition' => 'world_cup', 'season' => '2022', 'round' => 'Group', 'date' => '2022-11-'.mb_str_pad((string) (20 + $match), 2, '0', STR_PAD_LEFT), 'home' => 'Q'.(100 + $match), 'away' => 'Q'.(300 + $match), 'score' => [0, 0], 'ht' => null, 'et' => null, 'pens' => null, 'ref' => "of-m{$match}", 'retrieved' => '2026-12-01'];
            $martj[] = ['date' => '2022-11-'.mb_str_pad((string) (20 + $match), 2, '0', STR_PAD_LEFT), 'home' => 'Q'.(100 + $match), 'away' => 'Q'.(300 + $match), 'score' => [0, 0], 'tournament' => 'FIFA World Cup', 'city' => 'Doha', 'country' => 'Qatar', 'neutral' => true, 'ref' => "mj-m{$match}", 'retrieved' => '2026-12-01'];
        }

        $openGoals[] = ['match' => "of-m{$match}", 'team' => 'Q'.(100 + $match), 'scorer' => 'Q'.(1000 + $i), 'scorer_name' => "P{$i}", 'minute' => 1 + $i % 10, 'stoppage' => null, 'penalty' => false, 'own_goal' => false, 'ref' => "of-g{$i}", 'retrieved' => '2026-12-01'];
        $martjGoals[] = ['match' => "mj-m{$match}", 'team' => 'Q'.(100 + $match), 'scorer' => 'Q'.(1000 + $i), 'scorer_name' => "P{$i}", 'minute' => 1 + $i % 10, 'penalty' => false, 'own_goal' => false, 'ref' => "mj-g{$i}", 'retrieved' => '2026-12-01'];
    }

    return ['open' => $open, 'openGoals' => $openGoals, 'martj' => $martj, 'martjGoals' => $martjGoals];
}

/**
 * @param  array{open: list<array<string, mixed>>, openGoals: list<array<string, mixed>>, martj: list<array<string, mixed>>, martjGoals: list<array<string, mixed>>}  $data
 * @param  list<array<string, mixed>>  $review
 */
function checkWorldCupRun(array $data, array $review = []): CheckResult
{
    $result = (new Reconciler)->internationals($data['open'], $data['openGoals'], $data['martj'], $data['martjGoals'], []);

    return ReferenceChecks::worldCup2022($data['open'], $data['openGoals'], $data['martj'], $data['martjGoals'], $result['goals'], [...$result['review'], ...$review]);
}

it('passes the World Cup 2022 check with 172 paired goals in both sources', function () {
    $result = checkWorldCupRun(checkWorldCup());

    expect($result->passed)->toBeTrue()
        ->and($result->lines)->toBe([
            'World Cup 2022 goals: ok',
            '  openfootball: 172 goals (expected 172)',
            '  martj42: 172 goals (expected 172)',
            '  confirmed: 172, single: 0, conflicting: 0, unresolved: 0',
        ])
        ->and($result->values)->toBe(['openfootball' => 172, 'martj42' => 172, 'confirmed' => 172, 'single' => 0, 'conflicting' => 0, 'unresolved' => 0, 'unlisted' => 0]);
});

it('counts the martj42 goals on FIFA World Cup matches of 2022 only', function () {
    $data = checkWorldCup();
    $data['martj'][] = ['date' => '2022-09-01', 'home' => 'Q1', 'away' => 'Q2', 'score' => [1, 0], 'tournament' => 'Friendly', 'city' => 'x', 'country' => 'y', 'neutral' => false, 'ref' => 'mj-friendly', 'retrieved' => '2026-12-01'];
    $data['martj'][] = ['date' => '2018-06-20', 'home' => 'Q1', 'away' => 'Q2', 'score' => [1, 0], 'tournament' => 'FIFA World Cup', 'city' => 'x', 'country' => 'y', 'neutral' => false, 'ref' => 'mj-2018', 'retrieved' => '2026-12-01'];
    $data['martjGoals'][] = ['match' => 'mj-friendly', 'team' => 'Q1', 'scorer' => 'Q1', 'scorer_name' => 'F', 'minute' => 1, 'penalty' => false, 'own_goal' => false, 'ref' => 'mj-gf', 'retrieved' => '2026-12-01'];
    $data['martjGoals'][] = ['match' => 'mj-2018', 'team' => 'Q1', 'scorer' => 'Q1', 'scorer_name' => 'F', 'minute' => 1, 'penalty' => false, 'own_goal' => false, 'ref' => 'mj-gold', 'retrieved' => '2026-12-01'];

    expect(checkWorldCupRun($data)->passed)->toBeTrue();
});

it('fails the World Cup 2022 check when a goal is removed from one source', function (string $source) {
    $data = checkWorldCup();
    array_pop($data[$source]);

    $result = checkWorldCupRun($data);

    expect($result->passed)->toBeFalse()
        ->and($result->lines[0])->toBe('World Cup 2022 goals: FAILED');
})->with(['openfootball' => ['openGoals'], 'martj42' => ['martjGoals']]);

it('fails when both sources lack the same goal', function () {
    $data = checkWorldCup();
    array_pop($data['openGoals']);
    array_pop($data['martjGoals']);

    expect(checkWorldCupRun($data)->passed)->toBeFalse();
});

it('fails when a goal is neither paired to the same person nor on the review list, and passes when it is listed', function () {
    $data = checkWorldCup();
    $data['martjGoals'][5]['scorer'] = 'Q9';
    $data['martjGoals'][6]['scorer'] = null;
    $data['openGoals'][7]['scorer'] = null;

    $failed = checkWorldCupRun($data);
    $listed = checkWorldCupRun($data, [
        ['source' => 'martj42', 'ref' => 'mj-g6', 'kind' => 'person', 'name' => 'P6', 'team' => 'Q100', 'date' => '2022-11-20', 'reason' => 'unresolved', 'candidates' => []],
        ['source' => 'openfootball', 'ref' => 'of-g7', 'kind' => 'person', 'name' => 'P7', 'team' => 'Q100', 'date' => '2022-11-20', 'reason' => 'ambiguous', 'candidates' => ['Q1', 'Q2']],
    ]);

    expect($failed->passed)->toBeFalse()
        ->and($failed->values['unlisted'])->toBe(4)
        ->and($failed->lines)->toContain('  not paired and not on the review list: of-g7')
        ->and($listed->passed)->toBeTrue()
        ->and($listed->values)->toMatchArray(['confirmed' => 169, 'single' => 2, 'conflicting' => 1, 'unresolved' => 2, 'unlisted' => 0])
        ->and($listed->lines[3])->toBe('  confirmed: 169, single: 2, conflicting: 1, unresolved: 2');
});

it('fails when a conflicting goal is not on the review list', function () {
    $data = checkWorldCup();
    $data['martjGoals'][5]['scorer'] = 'Q9';
    $result = (new Reconciler)->internationals($data['open'], $data['openGoals'], $data['martj'], $data['martjGoals'], []);

    $without = ReferenceChecks::worldCup2022($data['open'], $data['openGoals'], $data['martj'], $data['martjGoals'], $result['goals'], []);
    $with = ReferenceChecks::worldCup2022($data['open'], $data['openGoals'], $data['martj'], $data['martjGoals'], $result['goals'], $result['review']);

    expect($without->passed)->toBeFalse()
        ->and($without->values['unlisted'])->toBe(2)
        ->and($with->passed)->toBeTrue();
});
