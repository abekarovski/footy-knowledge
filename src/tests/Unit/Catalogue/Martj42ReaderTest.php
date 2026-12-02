<?php

use App\Catalogue\Fetch\Martj42\Martj42Reader;
use App\Content\Drafting\Datasets;

/*
 * Martj42Reader on the recorded martj42/international_results files of tests/Fixtures/catalogue/martj42. results.csv,
 * goalscorers.csv and shootouts.csv hold whole rows of the 2022, 1954 and 1938 World Cups, a few friendlies and three
 * single rows; the rows that were cut are empty lines, so every row keeps its line number in the real file. former_names.csv is
 * whole. The README.md there says how they were made.
 */

const MARTJ42_SHA = 'ca84241bb3eed854a1956a2fab442fe4daad40dd';

function martj42Text(string $file): string
{
    return (string) file_get_contents(__DIR__.'/../../Fixtures/catalogue/martj42/'.$file);
}

/** @return list<array<string, mixed>> */
function martj42Results(): array
{
    return (new Martj42Reader)->results(martj42Text('results.csv'), Datasets::MARTJ42, MARTJ42_SHA, 'results.csv');
}

/** @return list<array<string, mixed>> */
function martj42Goals(): array
{
    return (new Martj42Reader)->goals(martj42Text('goalscorers.csv'), Datasets::MARTJ42, MARTJ42_SHA, 'goalscorers.csv');
}

it('reads a match with its line number in the real results.csv', function () {
    $matches = martj42Results();
    $qatar = array_values(array_filter($matches, fn (array $match) => $match['date'] === '2022-11-20' && $match['home_name'] === 'Qatar'));

    expect($matches)->toHaveCount(117)
        ->and($qatar)->toHaveCount(1)
        ->and($qatar[0])->toBe([
            'date' => '2022-11-20', 'home_name' => 'Qatar', 'away_name' => 'Ecuador', 'score' => [0, 2],
            'tournament' => 'FIFA World Cup', 'city' => 'Al Khor', 'country' => 'Qatar', 'neutral' => false,
            'ref' => 'martj42/international_results@ca84241bb3eed854a1956a2fab442fe4daad40dd:results.csv#L45728',
        ]);
});

it('reads a quoted city with a comma and the CONIFA row', function () {
    $matches = martj42Results();
    $byRef = array_column($matches, null, 'ref');
    $ref = fn (int $line) => "martj42/international_results@ca84241bb3eed854a1956a2fab442fe4daad40dd:results.csv#L$line";

    expect($byRef[$ref(11147)])->toMatchArray(['home_name' => 'United States', 'away_name' => 'China', 'city' => 'Washington, D.C.', 'country' => 'United States', 'tournament' => 'Friendly', 'score' => [1, 1]])
        ->and($byRef[$ref(37780)])->toBe([
            'date' => '2014-06-01', 'home_name' => 'Iraqi Kurdistan', 'away_name' => 'Arameans Suryoye', 'score' => [1, 2],
            'tournament' => 'CONIFA World Football Cup', 'city' => 'Östersund', 'country' => 'Sweden', 'neutral' => true,
            'ref' => $ref(37780),
        ]);
});

it('reads a neutral-ground final, scores after extra time and without the shootout', function () {
    $final = array_values(array_filter(martj42Results(), fn (array $match) => $match['date'] === '2022-12-18'));

    expect($final)->toHaveCount(1)
        ->and($final[0])->toMatchArray(['home_name' => 'Argentina', 'away_name' => 'France', 'score' => [3, 3], 'neutral' => true, 'city' => 'Lusail']);
});

it('reads the 172 goals of the 2022 World Cup on its 64 matches, none with added time in the minute', function () {
    $reader = new Martj42Reader;
    $matches = martj42Results();
    $goals = $reader->goalsOfTournament($matches, martj42Goals(), 'FIFA World Cup', '2022-11-20', '2022-12-18');

    expect(count(array_filter($matches, fn (array $match) => $match['tournament'] === 'FIFA World Cup' && $match['date'] >= '2022-11-20' && $match['date'] <= '2022-12-18')))->toBe(64)
        ->and($goals)->toHaveCount(172)
        // The reader refuses a minute that is not a whole number, so no row has "45+1".
        ->and(array_filter($goals, fn (array $goal) => ! is_int($goal['minute'])))->toBe([]);
});

it('reads a goal with team, scorer, minute and flags, an own goal on the benefiting team', function () {
    $aguerd = array_values(array_filter(martj42Goals(), fn (array $goal) => $goal['name'] === 'Nayef Aguerd'));

    expect($aguerd)->toHaveCount(1)
        ->and($aguerd[0])->toBe([
            'date' => '2022-12-01', 'home_name' => 'Canada', 'away_name' => 'Morocco', 'team_name' => 'Canada', 'name' => 'Nayef Aguerd',
            'minute' => 40, 'penalty' => false, 'own_goal' => true,
            'ref' => 'martj42/international_results@ca84241bb3eed854a1956a2fab442fe4daad40dd:goalscorers.csv#L42993',
        ]);

    $penalties = array_filter(martj42Goals(), fn (array $goal) => $goal['penalty']);
    expect($penalties)->not->toBe([]);
});

it('has no goal rows for friendlies', function () {
    $friendlies = array_filter(martj42Results(), fn (array $match) => $match['tournament'] === 'Friendly');

    expect($friendlies)->not->toBe([])
        ->and((new Martj42Reader)->goalsOfTournament(martj42Results(), martj42Goals(), 'Friendly'))->toBe([]);
});

it('reads the shootouts, the first shooter null where the file has none', function () {
    $shootouts = (new Martj42Reader)->shootouts(martj42Text('shootouts.csv'), Datasets::MARTJ42, MARTJ42_SHA, 'shootouts.csv');
    $byDate = array_column($shootouts, null, 'date');

    expect($shootouts)->toHaveCount(7)
        ->and($byDate['1967-08-22'])->toBe([
            'date' => '1967-08-22', 'home_name' => 'India', 'away_name' => 'Taiwan', 'winner_name' => 'Taiwan', 'first_shooter_name' => null,
            'ref' => 'martj42/international_results@ca84241bb3eed854a1956a2fab442fe4daad40dd:shootouts.csv#L2',
        ])
        ->and($byDate['2022-12-18'])->toBe([
            'date' => '2022-12-18', 'home_name' => 'Argentina', 'away_name' => 'France', 'winner_name' => 'Argentina', 'first_shooter_name' => 'France',
            'ref' => 'martj42/international_results@ca84241bb3eed854a1956a2fab442fe4daad40dd:shootouts.csv#L652',
        ]);
});

it('reads the 36 former names with their date ranges', function () {
    $names = (new Martj42Reader)->formerNames(martj42Text('former_names.csv'), Datasets::MARTJ42, MARTJ42_SHA, 'former_names.csv');

    expect($names)->toHaveCount(36)
        ->and($names[0])->toBe([
            'current' => 'Benin', 'former' => 'Dahomey', 'from' => '1959-11-08', 'to' => '1975-11-30',
            'ref' => 'martj42/international_results@ca84241bb3eed854a1956a2fab442fe4daad40dd:former_names.csv#L2',
        ])
        ->and(array_values(array_filter($names, fn (array $name) => $name['current'] === 'Russia')))->toHaveCount(2)
        ->and(array_column(array_filter($names, fn (array $name) => $name['current'] === 'Russia'), 'former'))->toBe(['Soviet Union', 'CIS'])
        ->and(array_filter($names, fn (array $name) => $name['from'] > $name['to']))->toBe([])
        // The Germany row the plan expected is not in the file; West Germany is linked by hand.
        ->and(array_filter($names, fn (array $name) => str_contains($name['current'].$name['former'], 'Germany')))->toBe([]);
});

it('gives every row a ref in the contract format with the full SHA', function () {
    $reader = new Martj42Reader;
    $rows = [
        'results.csv' => martj42Results(),
        'goalscorers.csv' => martj42Goals(),
        'shootouts.csv' => $reader->shootouts(martj42Text('shootouts.csv'), Datasets::MARTJ42, MARTJ42_SHA, 'shootouts.csv'),
        'former_names.csv' => $reader->formerNames(martj42Text('former_names.csv'), Datasets::MARTJ42, MARTJ42_SHA, 'former_names.csv'),
    ];

    foreach ($rows as $file => $list) {
        expect($list)->not->toBe([]);
        foreach ($list as $row) {
            expect($row['ref'])->toMatch('~^martj42/international_results@[0-9a-f]{40}:'.preg_quote($file, '~').'#L[1-9]\d*$~');
        }
        expect(count(array_unique(array_column($list, 'ref'))))->toBe(count($list));
    }
});

it('reads an unknown scorer and an unknown minute as null', function () {
    $csv = "date,home_team,away_team,team,scorer,minute,own_goal,penalty,assist\n1980-02-24,Vanuatu,Papua New Guinea,Vanuatu,NA,NA,FALSE,FALSE,NA\n";

    $goals = (new Martj42Reader)->goals($csv, Datasets::MARTJ42, MARTJ42_SHA, 'goalscorers.csv');

    expect($goals[0])->toMatchArray(['name' => null, 'minute' => null, 'team_name' => 'Vanuatu', 'own_goal' => false]);
});

it('skips a scheduled fixture with the score NA and keeps the line numbers of the rows after it', function () {
    $csv = "date,home_team,away_team,home_score,away_score,tournament,city,country,neutral\n"
        ."2026-06-11,Mexico,South Africa,NA,NA,FIFA World Cup,Mexico City,Mexico,FALSE\n"
        ."2022-11-20,Qatar,Ecuador,0,2,FIFA World Cup,Al Khor,Qatar,FALSE\n";

    $matches = (new Martj42Reader)->results($csv, Datasets::MARTJ42, MARTJ42_SHA, 'results.csv');

    expect($matches)->toHaveCount(1)
        ->and($matches[0])->toMatchArray(['home_name' => 'Qatar', 'score' => [0, 2], 'ref' => 'martj42/international_results@'.MARTJ42_SHA.':results.csv#L3']);
});

it('refuses a file with another header, a short row, a bad flag or a date that is not a date', function (string $csv) {
    expect(fn () => (new Martj42Reader)->results($csv, Datasets::MARTJ42, MARTJ42_SHA, 'results.csv'))->toThrow(RuntimeException::class);
})->with([
    'another header' => ["date,home,away\n1872-11-30,Scotland,England\n"],
    'a short row' => ["date,home_team,away_team,home_score,away_score,tournament,city,country,neutral\n1872-11-30,Scotland,England,0,0,Friendly,Glasgow\n"],
    'a bad flag' => ["date,home_team,away_team,home_score,away_score,tournament,city,country,neutral\n1872-11-30,Scotland,England,0,0,Friendly,Glasgow,Scotland,maybe\n"],
    'a bad date' => ["date,home_team,away_team,home_score,away_score,tournament,city,country,neutral\n30/11/1872,Scotland,England,0,0,Friendly,Glasgow,Scotland,FALSE\n"],
    'a score that is not a number' => ["date,home_team,away_team,home_score,away_score,tournament,city,country,neutral\n1872-11-30,Scotland,England,NA,0,Friendly,Glasgow,Scotland,FALSE\n"],
    'a quote that runs over lines' => ["date,home_team,away_team,home_score,away_score,tournament,city,country,neutral\n1872-11-30,Scotland,England,0,0,Friendly,\"Glasgow\n,Scotland,FALSE\n"],
]);

it('reads a file with Windows line endings the same as one with Unix line endings', function () {
    $unix = str_replace("\r\n", "\n", martj42Text('results.csv'));
    $reader = new Martj42Reader;

    expect($reader->results(str_replace("\n", "\r\n", $unix), Datasets::MARTJ42, MARTJ42_SHA, 'results.csv'))->toBe($reader->results($unix, Datasets::MARTJ42, MARTJ42_SHA, 'results.csv'))->toHaveCount(117);
});
