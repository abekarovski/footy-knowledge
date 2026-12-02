<?php

use App\Catalogue\Fetch\Openfootball\FootballTxtReader;
use App\Content\Drafting\Datasets;

/*
 * FootballTxtReader on the recorded Football.TXT files of tests/Fixtures/catalogue/openfootball: two England seasons,
 * three Champions League seasons and every Euro 1960 to 2024 (whole files, byte for byte, at the pinned commits).
 */

/**
 * @return list<array<string, mixed>>
 */
function footballTxtMatches(string $repo, string $path, string $competition, string $season): array
{
    return (new FootballTxtReader)->parse(
        (string) file_get_contents(__DIR__.'/../../../Fixtures/catalogue/openfootball/'.$repo.'/'.$path),
        $competition, $season, 'openfootball/'.$repo, Datasets::SHAS['openfootball/'.$repo], $path,
    );
}

/** @return list<array<string, mixed>> */
function euroMatches(int $year): array
{
    $folders = [1960 => 'france', 1964 => 'spain', 1968 => 'italy', 1972 => 'belgium', 1976 => 'yugoslavia', 1980 => 'italy', 1984 => 'france', 1988 => 'west-germany', 1992 => 'sweden', 1996 => 'england', 2000 => 'belgium-netherlands', 2004 => 'portugal', 2008 => 'austria-switzerland', 2012 => 'poland-ukraine', 2016 => 'france', 2021 => 'europe', 2024 => 'germany'];

    return footballTxtMatches('euro', "$year--{$folders[$year]}/euro.txt", 'euro', (string) $year);
}

/**
 * @param  list<array<string, mixed>>  $matches
 * @return array<string, mixed>
 */
function matchBetween(array $matches, string $home, string $away): array
{
    foreach ($matches as $match) {
        if ($match['home_name'] === $home && $match['away_name'] === $away) {
            return $match;
        }
    }

    throw new RuntimeException("No match $home - $away.");
}

it('reads the 1992-93 Premier League from the archive file: 462 matches, dates from the season, no half-time scores', function () {
    $matches = footballTxtMatches('england', 'archive/1990s/1992-93/1-premierleague.txt', 'premier_league', '1992-93');

    expect($matches)->toHaveCount(462)
        ->and($matches[0])->toBe([
            'competition' => 'premier_league',
            'season' => '1992-93',
            'round' => 'Matchday 1',
            'date' => '1992-08-15',
            'home_name' => 'Arsenal FC',
            'away_name' => 'Norwich City FC',
            'score' => [2, 4],
            'ht' => null,
            'et' => null,
            'pens' => null,
            'ref' => 'openfootball/england@9ee7a0c351805c99cc334478a9bf04b7d0432fec:archive/1990s/1992-93/1-premierleague.txt#L6',
            'goals' => [],
            'home_country' => null,
            'away_country' => null,
        ])
        ->and($matches[461]['date'])->toBe('1993-05-11')
        ->and($matches[461]['home_name'])->toBe('Queens Park Rangers FC')
        ->and(count(array_filter($matches, fn (array $match) => $match['home_name'] === 'Arsenal FC' || $match['away_name'] === 'Arsenal FC')))->toBe(42);
});

it('reads the 2009-10 Premier League with times, half-time scores and matches that share a time', function () {
    $matches = footballTxtMatches('england', '2009-10/1-premierleague.txt', 'premier_league', '2009-10');

    expect($matches)->toHaveCount(380)
        ->and($matches[0])->toMatchArray(['date' => '2009-08-15', 'home_name' => 'Aston Villa', 'away_name' => 'Wigan Athletic', 'score' => [0, 2], 'ht' => [0, 1], 'round' => 'Matchday 1'])
        ->and($matches[1])->toMatchArray(['date' => '2009-08-15', 'home_name' => 'Blackburn Rovers', 'away_name' => 'Manchester City', 'score' => [0, 2]])
        ->and(matchBetween($matches, 'Everton FC', 'Arsenal FC'))->toMatchArray(['score' => [1, 6], 'ht' => [0, 3], 'ref' => 'openfootball/england@9ee7a0c351805c99cc334478a9bf04b7d0432fec:2009-10/1-premierleague.txt#L17'])
        ->and(end($matches)['date'])->toBe('2010-05-09');
});

it('reads the Champions League with the country behind each club and the year from the season', function () {
    $matches = footballTxtMatches('champions-league', '2022-23/cl.txt', 'champions_league', '2022-23');

    expect($matches)->toHaveCount(125)
        ->and($matches[0])->toMatchArray([
            'round' => 'Group A', 'date' => '2022-09-07', 'home_name' => 'AFC Ajax', 'home_country' => 'NED',
            'away_name' => 'Rangers FC', 'away_country' => 'SCO', 'score' => [4, 0], 'ht' => [3, 0],
            'ref' => 'openfootball/champions-league@abfaeddc2ee3d14f99ecc163c9ddb46cb4d67cef:2022-23/cl.txt#L11',
        ])
        ->and(matchBetween($matches, 'AC Milan', 'Tottenham Hotspur')['date'])->toBe('2023-02-14')
        ->and(matchBetween($matches, 'Manchester City', 'Inter'))->toMatchArray(['round' => 'Final', 'date' => '2023-06-10', 'score' => [1, 0], 'ht' => [0, 0]]);
});

it('reads extra time and the shootout of a Champions League season, and its league phase', function () {
    $matches = footballTxtMatches('champions-league', '2020-21/cl.txt', 'champions_league', '2020-21');
    $extraTime = array_values(array_filter($matches, fn (array $match) => $match['et'] !== null));

    expect($matches)->toHaveCount(125)
        ->and($extraTime)->toHaveCount(1)
        ->and($extraTime[0]['score'])->not->toBeNull();

    $league = footballTxtMatches('champions-league', '2025-26/cl.txt', 'champions_league', '2025-26');
    expect($league)->toHaveCount(189)
        ->and($league[0])->toMatchArray(['round' => 'League, Matchday 1', 'date' => '2025-09-16', 'home_name' => 'Athletic Club', 'away_name' => 'Arsenal FC', 'score' => [0, 2], 'ht' => [0, 0]])
        ->and(matchBetween($league, 'Sport Lisboa e Benfica', 'Qarabağ Ağdam FK')['score'])->toBe([2, 3]);
});

it('reads every Euro: the number of matches each tournament played', function (int $year, int $count) {
    expect(euroMatches($year))->toHaveCount($count);
})->with([
    1960 => [1960, 4], 1964 => [1964, 4], 1968 => [1968, 5], 1972 => [1972, 4], 1976 => [1976, 4], 1980 => [1980, 14],
    1984 => [1984, 15], 1988 => [1988, 15], 1992 => [1992, 15], 1996 => [1996, 31], 2000 => [2000, 31],
    2004 => [2004, 31], 2008 => [2008, 31], 2012 => [2012, 31], 2016 => [2016, 51], 2021 => [2021, 51], 2024 => [2024, 51],
]);

it('reads no line of a Euro file that it cannot place', function () {
    $reader = new FootballTxtReader;
    foreach ([1960, 1976, 1980, 1984, 1996, 2016, 2021, 2024] as $year) {
        $folder = ['1960' => 'france', '1976' => 'yugoslavia', '1980' => 'italy', '1984' => 'france', '1996' => 'england', '2016' => 'france', '2021' => 'europe', '2024' => 'germany'][(string) $year];
        $text = (string) file_get_contents(__DIR__."/../../../Fixtures/catalogue/openfootball/euro/$year--$folder/euro.txt");

        expect($reader->skipped($text, 'euro', (string) $year, 'openfootball/euro', Datasets::SHAS['openfootball/euro'], 'p'))->toBe([]);
    }
});

it('reads Euro 2024 with the date, the round, the half-time score and the knockout dates', function () {
    $matches = euroMatches(2024);

    expect($matches[0])->toBe([
        'competition' => 'euro', 'season' => '2024', 'round' => 'Group A', 'date' => '2024-06-14',
        'home_name' => 'Germany', 'away_name' => 'Scotland', 'score' => [5, 1], 'ht' => [3, 0], 'et' => null, 'pens' => null,
        'ref' => 'openfootball/euro@88d150a6c8db43925ea327b87e990f653c999b11:2024--germany/euro.txt#L41',
        'goals' => [], 'home_country' => null, 'away_country' => null,
    ])
        ->and(matchBetween($matches, 'Spain', 'England'))->toMatchArray(['round' => 'Final', 'date' => '2024-07-14', 'score' => [2, 1], 'ht' => [0, 0]])
        ->and(matchBetween($matches, 'Switzerland', 'Italy'))->toMatchArray(['round' => 'Round of 16', 'date' => '2024-06-29', 'score' => [2, 0]]);
});

it('reads extra time and a shootout in the forms the files use', function () {
    $euro2021 = euroMatches(2021);
    $euro2016 = euroMatches(2016);

    // 3-2 pen. 1-1 a.e.t. (1-1, 0-1): shootout, score after extra time, then (full time, half time).
    expect(matchBetween($euro2021, 'Italy', 'England'))->toMatchArray(['date' => '2021-07-11', 'score' => [1, 1], 'et' => [1, 1], 'ht' => [0, 1], 'pens' => [3, 2]])
        // 2-1 a.e.t. (1-1, 1-1): decided in extra time.
        ->and(matchBetween($euro2021, 'England', 'Denmark'))->toMatchArray(['score' => [1, 1], 'et' => [2, 1], 'ht' => [1, 1], 'pens' => null])
        // 4-5 pen. 1-1 a.e.t. (0-0): only the half-time score, so the score after 90 minutes is unknown.
        ->and(matchBetween($euro2016, 'Switzerland', 'Poland'))->toMatchArray(['score' => null, 'et' => [1, 1], 'ht' => [0, 0], 'pens' => [4, 5]])
        ->and(matchBetween($euro2016, 'Portugal', 'France'))->toMatchArray(['round' => 'Final', 'score' => null, 'et' => [1, 0], 'ht' => [0, 0], 'pens' => null]);
});

it('reads the older Euro layouts: a score before the teams, the shootout in brackets, no dates', function () {
    // "v" between the teams and "a.e.t." after the score, the score after 90 minutes unknown.
    expect(matchBetween(euroMatches(1964), 'Spain', 'Hungary'))->toMatchArray(['date' => '1964-06-17', 'score' => null, 'et' => [2, 1], 'pens' => null, 'round' => 'Semi-finals'])
        // 0-0 after extra time was 0-0 after 90 minutes.
        ->and(matchBetween(euroMatches(1968), 'Italy', 'Soviet Union'))->toMatchArray(['date' => '1968-06-05', 'score' => [0, 0], 'et' => [0, 0]])
        ->and(array_values(array_filter(euroMatches(1968), fn (array $match) => $match['round'] === 'Final, Replay'))[0])->toMatchArray(['home_name' => 'Italy', 'away_name' => 'Yugoslavia', 'date' => '1968-06-10', 'score' => [2, 0]])
        // "2-2 a.e.t., 5-3 pen." with the date and venue on the line above the teams.
        ->and(matchBetween(euroMatches(1976), 'Czechoslovakia', 'West Germany'))->toMatchArray(['date' => '1976-06-20', 'score' => null, 'et' => [2, 2], 'pens' => [5, 3], 'round' => 'Final'])
        // "1-1 Italy (9-8 pen)": a shootout with no extra time.
        ->and(matchBetween(euroMatches(1980), 'Czechoslovakia', 'Italy'))->toMatchArray(['date' => '1980-06-21', 'score' => [1, 1], 'et' => null, 'pens' => [9, 8]])
        // "(aet, 4-2 pen)" after the teams.
        ->and(matchBetween(euroMatches(1996), 'England', 'Spain'))->toMatchArray(['date' => '1996-06-22', 'score' => [0, 0], 'et' => [0, 0], 'pens' => [4, 2]])
        // The date and venue before the teams on one line.
        ->and(matchBetween(euroMatches(1988), 'West Germany', 'Italy'))->toMatchArray(['date' => '1988-06-10', 'score' => [1, 1]]);
});

it('gives a match with no date in the file a null date', function () {
    $undated = array_values(array_filter(euroMatches(1984), fn (array $match) => $match['date'] === null));

    expect($undated)->toHaveCount(12)
        ->and($undated[0])->toMatchArray(['round' => 'Group 1', 'home_name' => 'France', 'away_name' => 'Denmark', 'score' => [1, 0]])
        ->and(matchBetween(euroMatches(1984), 'France', 'Portugal'))->toMatchArray(['date' => '1984-06-23', 'score' => null, 'et' => [3, 2], 'round' => 'Semi-finals'])
        ->and(count(array_filter(euroMatches(1992), fn (array $match) => $match['date'] === null)))->toBe(12);
});

it('never takes the first digit of a score for the day of a date', function () {
    $text = "= Test\n\n▪ Matchday 1\nSat Aug 15\n  Marseille   1-0  Augsburg\n  Mayence     2-2  Decatur\n";

    $matches = (new FootballTxtReader)->parse($text, 'premier_league', '2009-10', 'openfootball/england', str_repeat('b', 40), 'p');

    expect($matches)->toHaveCount(2)
        ->and($matches[0])->toMatchArray(['date' => '2009-08-15', 'home_name' => 'Marseille', 'away_name' => 'Augsburg', 'score' => [1, 0]])
        ->and($matches[1])->toMatchArray(['date' => '2009-08-15', 'home_name' => 'Mayence', 'away_name' => 'Decatur']);
});

it('skips a score it cannot attach to two teams and names the line', function () {
    $reader = new FootballTxtReader;
    $args = ["= Test\n\nJune 1\n  2-1 Nehoda\n  Spain 1-1 Italy\n", 'euro', '1980', 'openfootball/euro', str_repeat('c', 40), 'p'];

    expect($reader->parse(...$args))->toHaveCount(1)
        ->and($reader->skipped(...$args))->toBe([['ref' => 'openfootball/euro@'.str_repeat('c', 40).':p#L4', 'reason' => 'a score without two team names: 2-1 Nehoda']]);
});

it('refuses a season it cannot read', function () {
    expect(fn () => (new FootballTxtReader)->parse('x', 'premier_league', '09-10', 'openfootball/england', str_repeat('b', 40), 'p'))->toThrow(InvalidArgumentException::class);
});

it('reads a file with Windows line endings and a byte order mark the same as one with Unix line endings', function () {
    $path = __DIR__.'/../../../Fixtures/catalogue/openfootball/england/2009-10/1-premierleague.txt';
    $unix = str_replace("\r\n", "\n", (string) file_get_contents($path));
    $windows = "\xEF\xBB\xBF".str_replace("\n", "\r\n", $unix);
    $reader = new FootballTxtReader;
    $args = ['premier_league', '2009-10', 'openfootball/england', Datasets::SHAS['openfootball/england'], '2009-10/1-premierleague.txt'];

    expect($reader->parse($windows, ...$args))->toBe($reader->parse($unix, ...$args))->toHaveCount(380);
});

/**
 * @return list<string|null>
 */
function txtDates(string $text, string $competition, string $season): array
{
    return array_column((new FootballTxtReader)->parse($text, $competition, $season, 'openfootball/england', Datasets::SHAS['openfootball/england'], 'x.txt'), 'date');
}

it('puts a date without a year in the second year once the season is past its start month, also June to August of a season that was moved by the COVID-19 stop', function () {
    $text = <<<'TXT'
        = Premier League 2019/20

        ▪ Matchday 1
          Fri Aug 9
            20:00  Liverpool FC  4-1 (4-0)  Norwich City
          Sat Aug 10
            12:30  West Ham United  0-5 (0-1)  Manchester City

        ▪ Matchday 19
          Sun Dec 29
            Burnley  1-0  Everton

        ▪ Matchday 30
          Sat Jan 11
            Sheffield United  0-1  Liverpool FC

        ▪ Matchday 32
          Tue Jun 30
            Aston Villa  2-1  Crystal Palace
          Wed Jul 1
            Arsenal FC  4-0  Norwich City
          Sun Jul 26
            Norwich City  0-5  Manchester City
        TXT;

    expect(txtDates($text, 'premier_league', '2019-20'))->toBe(['2019-08-09', '2019-08-10', '2019-12-29', '2020-01-11', '2020-06-30', '2020-07-01', '2020-07-26']);
});

it('turns the year at a first date after the turn that is a Feb 29 of a leap year', function () {
    // 2023-24: the calendar year turns on Feb 29 2024, which does not exist in 2023.
    $text = <<<'TXT'
        = Premier League 2023/24

        ▪ Matchday 19
          Sat Dec 30
            Burnley  1-0  Everton

        ▪ Matchday 27
          Thu Feb 29
            Brentford FC  1-0  Wolverhampton Wanderers
          Sat Mar 2
            Arsenal FC  4-1  Newcastle United
        TXT;

    expect(txtDates($text, 'premier_league', '2023-24'))->toBe(['2023-12-30', '2024-02-29', '2024-03-02']);
});

it('reads the August 2020 final tournament of the 2019-20 Champions League in 2020', function () {
    $text = <<<'TXT'
        ▪ Group A
          Tue Sep 17
            Club Brugge  0-0  Galatasaray
          Wed Dec 11
            Galatasaray  1-0  Club Brugge

        ▪ Round of 16
          Tue Feb 18
            Atlético Madrid  1-0  Liverpool FC
          Fri Aug 7
            Manchester City  2-1  Real Madrid
          Sun Aug 23
            Paris Saint-Germain  0-1  Bayern München
        TXT;

    expect(txtDates($text, 'champions_league', '2019-20'))->toBe(['2019-09-17', '2019-12-11', '2020-02-18', '2020-08-07', '2020-08-23']);
});

it('keeps a date with a year and reads a one-year season in that year', function () {
    expect(txtDates("▪ Group A\n  Fri Jun 11 2021\n    Turkey  0-3  Italy\n  Sat Jun 12\n    Wales  1-1  Switzerland\n", 'euro', '2021'))->toBe(['2021-06-11', '2021-06-12']);
});

it('reads a Champions League listed group by group in the first year: a group that starts a day before the first group is no new year', function () {
    $text = <<<'TXT'
        ▪ Group A
          Wed Oct 21
            Bayern München  4-3  Atlético Madrid
          Tue Dec 9
            Atlético Madrid  0-0  Bayern München

        ▪ Group B
          Tue Oct 20
            Chelsea FC  0-0  Sevilla FC
          Wed Dec 2
            Sevilla FC  4-0  Chelsea FC

        ▪ Round of 16
          Tue Feb 16
            Real Madrid  3-1  Atalanta
          Sat May 29
            Manchester City  1-2  Chelsea FC
        TXT;

    expect(txtDates($text, 'champions_league', '2020-21'))->toBe(['2020-10-21', '2020-12-09', '2020-10-20', '2020-12-02', '2021-02-16', '2021-05-29']);
});

it('dates every match of the recorded 2020-21 Champions League file between its first matchday and the final', function () {
    $dates = array_column(footballTxtMatches('champions-league', '2020-21/cl.txt', 'champions_league', '2020-21'), 'date');

    expect(min($dates))->toBe('2020-10-20')
        ->and(max($dates))->toBe('2021-05-29');
});
