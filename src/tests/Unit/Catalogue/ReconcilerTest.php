<?php

use App\Catalogue\Reconciler;

/*
 * Reconciler on small inline rows in the committed snapshot format: no database, no HTTP, no files.
 */

const REC_ARG = 'Q79800';
const REC_FRA = 'Q142';
const REC_GER = 'Q43310';
const REC_BRA = 'Q79904';

/** @param array<string, mixed> $overrides */
function recOpenMatch(array $overrides = []): array
{
    return array_merge([
        'competition' => 'world_cup', 'season' => '2022', 'round' => 'Final', 'date' => '2022-12-18',
        'home' => REC_ARG, 'away' => REC_FRA, 'score' => [2, 2], 'ht' => [2, 0], 'et' => [3, 3], 'pens' => [4, 2],
        'ref' => 'of-m1', 'retrieved' => '2026-12-01',
    ], $overrides);
}

/** @param array<string, mixed> $overrides */
function recMartjMatch(array $overrides = []): array
{
    return array_merge([
        'date' => '2022-12-18', 'home' => REC_ARG, 'away' => REC_FRA, 'score' => [3, 3], 'tournament' => 'FIFA World Cup',
        'city' => 'Lusail', 'country' => 'Qatar', 'neutral' => true, 'ref' => 'mj-m1', 'retrieved' => '2026-12-01',
    ], $overrides);
}

/** @param array<string, mixed> $overrides */
function recOpenGoal(array $overrides = []): array
{
    return array_merge([
        'match' => 'of-m1', 'team' => REC_ARG, 'scorer' => 'Q615', 'scorer_name' => 'Lionel Messi', 'minute' => 23,
        'stoppage' => null, 'penalty' => true, 'own_goal' => false, 'ref' => 'of-g1', 'retrieved' => '2026-12-01',
    ], $overrides);
}

/** @param array<string, mixed> $overrides */
function recMartjGoal(array $overrides = []): array
{
    return array_merge([
        'match' => 'mj-m1', 'team' => REC_ARG, 'scorer' => 'Q615', 'scorer_name' => 'Lionel Messi', 'minute' => 23,
        'penalty' => true, 'own_goal' => false, 'ref' => 'mj-g1', 'retrieved' => '2026-12-01',
    ], $overrides);
}

/**
 * @param  list<array<string, mixed>>  $openMatches
 * @param  list<array<string, mixed>>  $openGoals
 * @param  list<array<string, mixed>>  $martjMatches
 * @param  list<array<string, mixed>>  $martjGoals
 * @param  list<array<string, mixed>>  $shootouts
 */
function recRun(array $openMatches = [], array $openGoals = [], array $martjMatches = [], array $martjGoals = [], array $shootouts = []): array
{
    return (new Reconciler)->internationals($openMatches, $openGoals, $martjMatches, $martjGoals, $shootouts);
}

it('confirms a goal both sources agree on, whatever the stoppage time', function () {
    $result = recRun(
        [recOpenMatch()],
        [recOpenGoal(['minute' => 90, 'stoppage' => 13, 'ref' => 'of-g2', 'penalty' => false])],
        [recMartjMatch()],
        [recMartjGoal(['minute' => 90, 'penalty' => false, 'ref' => 'mj-g2'])],
    );

    expect($result['goals'])->toHaveCount(1)
        ->and($result['goals'][0]['confirmation'])->toBe('confirmed')
        ->and($result['goals'][0]['source'])->toBe('openfootball')
        ->and($result['goals'][0]['sources'])->toBe(['openfootball', 'martj42'])
        ->and($result['goals'][0]['refs'])->toBe(['of-g2', 'mj-g2'])
        ->and($result['goals'][0]['row']['stoppage'])->toBe(13)
        ->and($result['goals'][0]['other']['ref'])->toBe('mj-g2')
        ->and($result['review'])->toBe([]);
});

it('confirms a match whose score after extra time agrees', function () {
    $result = recRun([recOpenMatch()], [], [recMartjMatch()]);

    expect($result['matches'])->toHaveCount(1)
        ->and($result['matches'][0]['confirmation'])->toBe('confirmed')
        ->and($result['matches'][0]['sources'])->toBe(['openfootball', 'martj42'])
        ->and($result['matches'][0]['refs'])->toBe(['of-m1', 'mj-m1'])
        ->and($result['matches'][0]['row']['ref'])->toBe('of-m1');
});

it('compares the plain score when openfootball has no extra time', function () {
    $result = recRun([recOpenMatch(['score' => [1, 0], 'et' => null, 'pens' => null])], [], [recMartjMatch(['score' => [1, 0]])]);

    expect($result['matches'][0]['confirmation'])->toBe('confirmed');
});

it('marks a match with another score conflicting, with the primary values, both refs and a review line', function () {
    $result = recRun([recOpenMatch()], [], [recMartjMatch(['score' => [3, 2]])]);

    expect($result['matches'][0]['confirmation'])->toBe('conflicting')
        ->and($result['matches'][0]['row']['score'])->toBe([2, 2])
        ->and($result['matches'][0]['refs'])->toBe(['of-m1', 'mj-m1'])
        ->and($result['review'])->toBe([[
            'source' => 'openfootball',
            'ref' => 'of-m1',
            'kind' => 'match',
            'name' => REC_ARG.' v '.REC_FRA,
            'team' => null,
            'date' => '2022-12-18',
            'reason' => 'conflicting',
            'candidates' => [],
        ]]);
});

it('pairs a match listed the other way round and flips the martj42 score', function () {
    $result = recRun(
        [recOpenMatch(['score' => [1, 0], 'et' => null, 'pens' => null])],
        [],
        [recMartjMatch(['home' => REC_FRA, 'away' => REC_ARG, 'score' => [0, 1]])],
    );

    expect($result['matches'])->toHaveCount(1)
        ->and($result['matches'][0]['confirmation'])->toBe('confirmed');
});

it('keeps a match one source has as single, with its own source as primary', function () {
    $result = recRun(
        [recOpenMatch(), recOpenMatch(['competition' => 'premier_league', 'ref' => 'of-club', 'date' => '2016-05-07'])],
        [],
        [recMartjMatch(['date' => '2022-12-17', 'home' => REC_BRA, 'away' => REC_GER, 'ref' => 'mj-friendly', 'tournament' => 'Friendly'])],
    );

    $byRef = array_column($result['matches'], null, 'key');
    expect($result['matches'])->toHaveCount(2)
        ->and(array_column($result['matches'], 'confirmation'))->toBe(['single', 'single'])
        ->and(array_column($result['matches'], 'source'))->toBe(['martj42', 'openfootball'])
        ->and($byRef)->toHaveKeys(['2022-12-17|'.REC_BRA.'|'.REC_GER, '2022-12-18|'.REC_ARG.'|'.REC_FRA]);
});

it('marks a goal with another scorer at the same team and minute conflicting and lists it', function () {
    $result = recRun(
        [recOpenMatch()],
        [recOpenGoal()],
        [recMartjMatch()],
        [recMartjGoal(['scorer' => 'Q1', 'scorer_name' => 'Somebody'])],
    );

    expect($result['goals'])->toHaveCount(1)
        ->and($result['goals'][0]['confirmation'])->toBe('conflicting')
        ->and($result['goals'][0]['row']['scorer'])->toBe('Q615')
        ->and($result['goals'][0]['refs'])->toBe(['of-g1', 'mj-g1'])
        ->and($result['review'])->toBe([[
            'source' => 'openfootball',
            'ref' => 'of-g1',
            'kind' => 'goal',
            'name' => 'Lionel Messi',
            'team' => REC_ARG,
            'date' => '2022-12-18',
            'reason' => 'conflicting',
            'candidates' => ['Q615', 'Q1'],
        ]]);
});

it('marks a goal whose penalty or own goal flag differs conflicting', function (array $martjGoal) {
    $result = recRun([recOpenMatch()], [recOpenGoal()], [recMartjMatch()], [recMartjGoal($martjGoal)]);

    expect($result['goals'])->toHaveCount(1)
        ->and($result['goals'][0]['confirmation'])->toBe('conflicting')
        ->and($result['review'][0]['candidates'])->toBe(['Q615']);
})->with([
    'penalty' => [['penalty' => false]],
    'own goal' => [['own_goal' => true]],
]);

it('never confirms a goal with a null scorer on either side', function (array $openGoal, array $martjGoal) {
    $result = recRun([recOpenMatch()], [recOpenGoal($openGoal)], [recMartjMatch()], [recMartjGoal($martjGoal)]);

    expect($result['goals'])->toHaveCount(1)
        ->and($result['goals'][0]['confirmation'])->toBe('single')
        ->and($result['goals'][0]['sources'])->toBe(['openfootball'])
        ->and($result['goals'][0]['refs'])->toBe(['of-g1'])
        ->and($result['goals'][0]['other']['ref'])->toBe('mj-g1');
})->with([
    'openfootball null' => [['scorer' => null], []],
    'martj42 null' => [[], ['scorer' => null]],
    'both null' => [['scorer' => null], ['scorer' => null]],
]);

it('keeps goals that only one source has as single and pairs the rest', function () {
    $result = recRun(
        [recOpenMatch()],
        [recOpenGoal(), recOpenGoal(['minute' => 36, 'ref' => 'of-g2', 'scorer' => 'Q2', 'penalty' => false])],
        [recMartjMatch()],
        [recMartjGoal(), recMartjGoal(['minute' => 80, 'ref' => 'mj-g3', 'scorer' => 'Q3', 'team' => REC_FRA, 'penalty' => false])],
    );

    expect(array_column($result['goals'], 'confirmation'))->toBe(['confirmed', 'single', 'single'])
        ->and(array_column($result['goals'], 'source'))->toBe(['openfootball', 'openfootball', 'martj42'])
        ->and($result['review'])->toBe([]);
});

it('confirms one goal that one source lists at 90+3 and the other at 93', function () {
    $result = recRun(
        [recOpenMatch()],
        [recOpenGoal(['minute' => 90, 'stoppage' => 3, 'penalty' => false])],
        [recMartjMatch()],
        [recMartjGoal(['minute' => 93, 'penalty' => false])],
    );

    expect($result['goals'])->toHaveCount(1)
        ->and($result['goals'][0]['confirmation'])->toBe('confirmed')
        ->and($result['goals'][0]['refs'])->toBe(['of-g1', 'mj-g1'])
        ->and($result['goals'][0]['row']['stoppage'])->toBe(3)
        ->and($result['review'])->toBe([]);
});

it('marks one goal of the same scorer at another minute conflicting, not two single goals', function () {
    $result = recRun(
        [recOpenMatch()],
        [recOpenGoal(['minute' => 45, 'stoppage' => 2, 'penalty' => false])],
        [recMartjMatch()],
        [recMartjGoal(['minute' => 50, 'penalty' => false])],
    );

    expect($result['goals'])->toHaveCount(1)
        ->and($result['goals'][0]['confirmation'])->toBe('conflicting')
        ->and($result['goals'][0]['refs'])->toBe(['of-g1', 'mj-g1'])
        ->and($result['review'][0]['candidates'])->toBe(['Q615']);
});

it('pairs the goals of one scorer at other minutes by the closest minute', function () {
    $result = recRun(
        [recOpenMatch()],
        [recOpenGoal(['minute' => 10, 'ref' => 'of-a', 'penalty' => false]), recOpenGoal(['minute' => 60, 'ref' => 'of-b', 'penalty' => false])],
        [recMartjMatch()],
        [recMartjGoal(['minute' => 61, 'ref' => 'mj-b', 'penalty' => false]), recMartjGoal(['minute' => 11, 'ref' => 'mj-a', 'penalty' => false])],
    );

    expect(array_column($result['goals'], 'refs'))->toBe([['of-a', 'mj-a'], ['of-b', 'mj-b']])
        ->and(array_column($result['goals'], 'confirmation'))->toBe(['conflicting', 'conflicting']);
});

it('pairs each scorer with their own goal when one source is a minute off, not the other scorer at the same minute', function () {
    $result = recRun(
        [recOpenMatch()],
        [recOpenGoal(['scorer' => 'Q1', 'minute' => 16, 'ref' => 'of-a', 'penalty' => false]), recOpenGoal(['scorer' => 'Q2', 'minute' => 17, 'ref' => 'of-b', 'penalty' => false])],
        [recMartjMatch()],
        [recMartjGoal(['scorer' => 'Q1', 'minute' => 17, 'ref' => 'mj-a', 'penalty' => false]), recMartjGoal(['scorer' => 'Q2', 'minute' => 18, 'ref' => 'mj-b', 'penalty' => false])],
    );

    expect(array_column($result['goals'], 'refs'))->toBe([['of-a', 'mj-a'], ['of-b', 'mj-b']])
        ->and(array_column($result['goals'], 'confirmation'))->toBe(['conflicting', 'conflicting']);
});

it('keeps a goal with the same minute but another penalty flag conflicting after stoppage normalising', function () {
    $result = recRun(
        [recOpenMatch()],
        [recOpenGoal(['minute' => 90, 'stoppage' => 3, 'penalty' => true])],
        [recMartjMatch()],
        [recMartjGoal(['minute' => 93, 'penalty' => false])],
    );

    expect($result['goals'])->toHaveCount(1)
        ->and($result['goals'][0]['confirmation'])->toBe('conflicting');
});

it('pairs goals with an unknown scorer in minute order when both sources have as many left', function () {
    $result = recRun(
        [recOpenMatch()],
        [recOpenGoal(['scorer' => null, 'minute' => 20, 'ref' => 'of-a', 'penalty' => false]), recOpenGoal(['scorer' => null, 'minute' => 70, 'ref' => 'of-b', 'penalty' => false])],
        [recMartjMatch()],
        [recMartjGoal(['minute' => 71, 'ref' => 'mj-b', 'scorer' => 'Q2', 'penalty' => false]), recMartjGoal(['minute' => 21, 'ref' => 'mj-a', 'scorer' => 'Q1', 'penalty' => false])],
    );

    expect($result['goals'])->toHaveCount(2)
        ->and(array_column($result['goals'], 'confirmation'))->toBe(['single', 'single'])
        ->and(array_column($result['goals'], 'refs'))->toBe([['of-a'], ['of-b']])
        ->and(array_column(array_column($result['goals'], 'other'), 'ref'))->toBe(['mj-a', 'mj-b']);
});

it('leaves goals with an unknown scorer single when the sources have a different number left', function () {
    $result = recRun(
        [recOpenMatch()],
        [recOpenGoal(['scorer' => null, 'minute' => 20, 'ref' => 'of-a', 'penalty' => false])],
        [recMartjMatch()],
        [recMartjGoal(['minute' => 21, 'ref' => 'mj-a', 'scorer' => 'Q1', 'penalty' => false]), recMartjGoal(['minute' => 70, 'ref' => 'mj-b', 'scorer' => 'Q2', 'penalty' => false])],
    );

    expect($result['goals'])->toHaveCount(3)
        ->and(array_column($result['goals'], 'confirmation'))->toBe(['single', 'single', 'single'])
        ->and($result['goals'][0]['other'])->toBeNull();
});

it('lists one goal once when the two sources spell the scorer differently and the minute differs', function () {
    $result = recRun(
        [recOpenMatch()],
        [recOpenGoal(['scorer' => 'Q615', 'scorer_name' => 'Lionel MESSI', 'minute' => 36, 'penalty' => false])],
        [recMartjMatch()],
        [recMartjGoal(['scorer' => 'Q615', 'scorer_name' => 'Lionel Andrés Messi', 'minute' => 37, 'penalty' => false])],
    );

    expect($result['goals'])->toHaveCount(1)
        ->and(Reconciler::counts($result['goals'])['single'])->toBe(0);
});

it('keeps goals of an unpaired match as single from their own source', function () {
    $result = recRun(
        [recOpenMatch()],
        [recOpenGoal()],
        [],
        [],
    );

    expect($result['goals'][0]['confirmation'])->toBe('single')
        ->and($result['goals'][0]['source'])->toBe('openfootball');
});

it('pairs two goals of one scorer in the same minute one to one', function () {
    $result = recRun(
        [recOpenMatch()],
        [recOpenGoal(['ref' => 'of-a']), recOpenGoal(['ref' => 'of-b'])],
        [recMartjMatch()],
        [recMartjGoal(['ref' => 'mj-a']), recMartjGoal(['ref' => 'mj-b'])],
    );

    expect(array_column($result['goals'], 'confirmation'))->toBe(['confirmed', 'confirmed'])
        ->and(array_column($result['goals'], 'refs'))->toBe([['of-a', 'mj-a'], ['of-b', 'mj-b']]);
});

it('confirms a shootout both sources give the same winner for, and flags another winner', function () {
    $agree = recRun([recOpenMatch()], [], [recMartjMatch()], [], [['match' => 'mj-m1', 'winner' => REC_ARG, 'first_shooter' => REC_FRA, 'ref' => 'mj-s1', 'retrieved' => '2026-12-01']]);
    $differ = recRun([recOpenMatch()], [], [recMartjMatch()], [], [['match' => 'mj-m1', 'winner' => REC_FRA, 'first_shooter' => REC_FRA, 'ref' => 'mj-s1', 'retrieved' => '2026-12-01']]);
    $openOnly = recRun([recOpenMatch()]);

    expect($agree['shootouts'])->toHaveCount(1)
        ->and($agree['shootouts'][0]['confirmation'])->toBe('confirmed')
        ->and($agree['shootouts'][0]['row']['winner'])->toBe(REC_ARG)
        ->and($agree['shootouts'][0]['refs'])->toBe(['of-m1', 'mj-s1'])
        ->and($differ['shootouts'][0]['confirmation'])->toBe('conflicting')
        ->and($differ['shootouts'][0]['row']['winner'])->toBe(REC_ARG)
        ->and($differ['review'][0]['kind'])->toBe('match')
        ->and($differ['review'][0]['reason'])->toBe('conflicting')
        ->and($openOnly['shootouts'][0]['confirmation'])->toBe('single')
        ->and($openOnly['shootouts'][0]['source'])->toBe('openfootball');
});

it('gives a martj42 shootout without an openfootball one as single', function () {
    $result = recRun([], [], [recMartjMatch(['tournament' => 'Friendly'])], [], [['match' => 'mj-m1', 'winner' => REC_FRA, 'first_shooter' => null, 'ref' => 'mj-s1', 'retrieved' => '2026-12-01']]);

    expect($result['shootouts'])->toHaveCount(1)
        ->and($result['shootouts'][0]['confirmation'])->toBe('single')
        ->and($result['shootouts'][0]['source'])->toBe('martj42');
});

it('confirms a season winner openfootball and Wikidata agree on', function () {
    $open = [['competition' => 'Q9448', 'season' => '2015-16', 'team' => 'Q19', 'ref' => 'of-w1']];
    $editions = [['qid' => 'Q1', 'competition' => 'Q9448', 'season' => '2015-16', 'start' => null, 'end' => null, 'winner' => ['team' => 'Q19', 'ref' => 'wd-w1'], 'teams' => [], 'ref' => 'wd-e1', 'retrieved' => '2026-12-01']];

    $result = (new Reconciler)->winners($open, $editions);

    expect($result['facts'])->toHaveCount(1)
        ->and($result['facts'][0]['confirmation'])->toBe('confirmed')
        ->and($result['facts'][0]['source'])->toBe('wikidata')
        ->and($result['facts'][0]['sources'])->toBe(['wikidata', 'openfootball'])
        ->and($result['facts'][0]['refs'])->toBe(['wd-w1', 'of-w1'])
        ->and($result['review'])->toBe([]);
});

it('marks a winner the sources disagree on conflicting, with Wikidata\'s value and a review line', function () {
    $open = [['competition' => 'Q9448', 'season' => '2015-16', 'team' => 'Q50', 'ref' => 'of-w1']];
    $editions = [['qid' => 'Q1', 'competition' => 'Q9448', 'season' => '2015-16', 'start' => null, 'end' => null, 'winner' => ['team' => 'Q19', 'ref' => 'wd-w1'], 'teams' => [], 'ref' => 'wd-e1', 'retrieved' => '2026-12-01']];

    $result = (new Reconciler)->winners($open, $editions);

    expect($result['facts'][0]['confirmation'])->toBe('conflicting')
        ->and($result['facts'][0]['row']['team'])->toBe('Q19')
        ->and($result['facts'][0]['refs'])->toBe(['wd-w1', 'of-w1'])
        ->and($result['review'])->toBe([[
            'source' => 'wikidata',
            'ref' => 'wd-w1',
            'kind' => 'winner',
            'name' => 'Q9448 2015-16',
            'team' => 'Q19',
            'date' => null,
            'reason' => 'conflicting',
            'candidates' => ['Q19', 'Q50'],
        ]]);
});

it('keeps winners one source has as single', function () {
    $open = [['competition' => 'Q9448', 'season' => '2014-15', 'team' => 'Q50', 'ref' => 'of-w1']];
    $editions = [
        ['qid' => 'Q1', 'competition' => 'Q9448', 'season' => '2015-16', 'start' => null, 'end' => null, 'winner' => ['team' => 'Q19', 'ref' => 'wd-w1'], 'teams' => [], 'ref' => 'wd-e1', 'retrieved' => '2026-12-01'],
        ['qid' => 'Q2', 'competition' => 'Q9448', 'season' => '2014-15', 'start' => null, 'end' => null, 'winner' => null, 'teams' => [], 'ref' => 'wd-e2', 'retrieved' => '2026-12-01'],
    ];

    $result = (new Reconciler)->winners($open, $editions);

    expect(array_column($result['facts'], 'confirmation'))->toBe(['single', 'single'])
        ->and(array_column($result['facts'], 'source'))->toBe(['openfootball', 'wikidata']);
});

it('counts facts by confirmation', function () {
    $result = recRun(
        [recOpenMatch()],
        [recOpenGoal(), recOpenGoal(['minute' => 36, 'ref' => 'of-g2', 'scorer' => 'Q2'])],
        [recMartjMatch()],
        [recMartjGoal(), recMartjGoal(['minute' => 36, 'ref' => 'mj-g2', 'scorer' => 'Q7'])],
    );

    expect(Reconciler::counts($result['goals']))->toBe(['confirmed' => 1, 'single' => 0, 'conflicting' => 1])
        ->and(Reconciler::counts([]))->toBe(['confirmed' => 0, 'single' => 0, 'conflicting' => 0]);
});
