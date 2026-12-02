<?php

use App\Catalogue\Fetch\Openfootball\WorldCupReader;
use App\Content\Drafting\Datasets;

/*
 * WorldCupReader on the recorded openfootball/worldcup.json files of
 * tests/Fixtures/catalogue/openfootball/worldcup.json: 2022 (both files) and 1954 (both files), whole files, byte for
 * byte, at the pinned commit.
 */

const WORLD_CUP_SHA = '516d3825c3bd23fdc298c4014e84bde78f2d4965';

function worldCupFile(int $year, bool $full): string
{
    return (string) file_get_contents(__DIR__."/../../../Fixtures/catalogue/openfootball/worldcup.json/$year/".($full ? 'worldcup-full.json' : 'worldcup.json'));
}

/** @return list<array<string, mixed>> */
function worldCupMatches(int $year, bool $full = true): array
{
    return (new WorldCupReader)->parse(worldCupFile($year, $full), (string) $year, Datasets::OPENFOOTBALL_WORLDCUP, WORLD_CUP_SHA, "$year/".($full ? 'worldcup-full.json' : 'worldcup.json'));
}

/**
 * @param  list<array<string, mixed>>  $matches
 * @return array<string, mixed>
 */
function worldCupMatch(array $matches, string $home, string $away): array
{
    foreach ($matches as $match) {
        if ($match['home_name'] === $home && $match['away_name'] === $away) {
            return $match;
        }
    }

    throw new RuntimeException("No match $home - $away.");
}

it('reads the 64 matches and 172 goals of the 2022 World Cup with scorer, minute and stoppage', function () {
    $matches = worldCupMatches(2022);
    $goals = array_merge(...array_column($matches, 'goals'));

    expect($matches)->toHaveCount(64)
        ->and($goals)->toHaveCount(172)
        ->and(array_filter($goals, fn (array $goal) => $goal['name'] === '' || ! is_int($goal['minute'])))->toBe([]);

    expect($matches[0])->toMatchArray([
        'competition' => 'world_cup', 'season' => '2022', 'round' => 'First stage, Group A', 'date' => '2022-11-20',
        'home_name' => 'Qatar', 'away_name' => 'Ecuador', 'score' => [0, 2], 'ht' => null, 'et' => null, 'pens' => null,
        'ref' => 'openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:2022/worldcup-full.json#/matches/0',
    ])
        ->and($matches[0]['goals'])->toBe([
            ['side' => 'away', 'name' => 'Enner VALENCIA', 'minute' => 16, 'stoppage' => null, 'penalty' => true, 'own_goal' => false, 'ref' => 'openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:2022/worldcup-full.json#/matches/0/goals2/0'],
            ['side' => 'away', 'name' => 'Enner VALENCIA', 'minute' => 31, 'stoppage' => null, 'penalty' => false, 'own_goal' => false, 'ref' => 'openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:2022/worldcup-full.json#/matches/0/goals2/1'],
        ]);
});

it('splits a minute such as 90+13 into minute and stoppage', function () {
    $iran = worldCupMatch(worldCupMatches(2022), 'England', 'Iran');
    $stoppage = array_values(array_filter($iran['goals'], fn (array $goal) => $goal['stoppage'] !== null));

    expect($iran['score'])->toBe([6, 2])
        ->and($stoppage)->toHaveCount(2)
        ->and($stoppage[0])->toMatchArray(['side' => 'home', 'name' => 'Raheem STERLING', 'minute' => 45, 'stoppage' => 1])
        ->and($stoppage[1])->toMatchArray(['side' => 'away', 'name' => 'Mehdi TAREMI', 'minute' => 90, 'stoppage' => 13, 'penalty' => true]);

    $brazil = worldCupMatch(worldCupMatches(2022), 'Croatia', 'Brazil');
    expect(array_values(array_filter($brazil['goals'], fn (array $goal) => $goal['name'] === 'NEYMAR'))[0])->toMatchArray(['minute' => 105, 'stoppage' => 1]);
});

it('puts an own goal on the team that benefits', function () {
    $matches = worldCupMatches(2022);
    $own = array_values(array_filter(array_merge(...array_column($matches, 'goals')), fn (array $goal) => $goal['own_goal']));

    expect($own)->toHaveCount(2);

    // Nayef Aguerd (Morocco) scored against his own side: the goal is Canada's, the home side.
    $canada = worldCupMatch($matches, 'Canada', 'Morocco');
    expect($canada['score'])->toBe([1, 2])
        ->and(array_values(array_filter($canada['goals'], fn (array $goal) => $goal['own_goal']))[0])->toMatchArray(['side' => 'home', 'name' => 'Nayef AGUERD', 'minute' => 40]);

    // Enzo Fernandez (Argentina) own goal: Australia's, the away side.
    $argentina = worldCupMatch($matches, 'Argentina', 'Australia');
    expect(array_values(array_filter($argentina['goals'], fn (array $goal) => $goal['own_goal']))[0])->toMatchArray(['side' => 'away', 'name' => 'Enzo FERNANDEZ', 'minute' => 77]);
});

it('counts the score after 90 minutes of a match that went to extra time from its goals', function () {
    $final = worldCupMatch(worldCupMatches(2022), 'Argentina', 'France');

    // worldcup-full.json gives {"et": [3, 3], "p": [4, 2]} only.
    expect($final)->toMatchArray(['round' => 'Final', 'date' => '2022-12-18', 'score' => [2, 2], 'et' => [3, 3], 'pens' => [4, 2]])
        ->and($final['goals'])->toHaveCount(6);

    // 0-0 after extra time was 0-0 after 90 minutes, with no goal to count.
    expect(worldCupMatch(worldCupMatches(2022), 'Morocco', 'Spain'))->toMatchArray(['score' => [0, 0], 'et' => [0, 0], 'pens' => [3, 0], 'goals' => []]);
});

it('agrees with the plain worldcup.json on every score of 2022', function () {
    $full = worldCupMatches(2022);
    $plain = worldCupMatches(2022, false);

    expect($plain)->toHaveCount(64)
        ->and(array_merge(...array_column($plain, 'goals')))->toHaveCount(172)
        ->and($plain[0])->toMatchArray(['score' => [0, 2], 'ht' => [0, 2], 'ref' => 'openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:2022/worldcup.json#/matches/0']);

    // The two files list the matches in another order, and a few with the teams the other way round.
    $plainByKey = [];
    foreach ($plain as $match) {
        $plainByKey[$match['date'].'|'.$match['home_name'].'|'.$match['away_name']] = $match;
    }
    foreach ($full as $match) {
        $other = $plainByKey[$match['date'].'|'.$match['home_name'].'|'.$match['away_name']] ?? null;
        expect($other)->not->toBeNull()
            ->and([$other['score'], $other['et'], $other['pens']])->toBe([$match['score'], $match['et'], $match['pens']]);
    }
    $final = worldCupMatch($plain, 'Argentina', 'France');
    expect($final)->toMatchArray(['score' => [2, 2], 'ht' => [2, 0], 'et' => [3, 3], 'pens' => [4, 2]]);
});

it('adds the goals of every match up to its score after extra time', function () {
    foreach ([2022, 1954] as $year) {
        foreach (worldCupMatches($year) as $match) {
            $home = count(array_filter($match['goals'], fn (array $goal) => $goal['side'] === 'home'));
            $away = count($match['goals']) - $home;

            expect([$home, $away])->toBe($match['et'] ?? $match['score']);
        }
    }
});

it('reads the 1954 World Cup with West Germany, 140 goals and the extra-time matches', function () {
    $matches = worldCupMatches(1954);

    expect($matches)->toHaveCount(26)
        ->and(array_merge(...array_column($matches, 'goals')))->toHaveCount(140);

    $names = array_unique([...array_column($matches, 'home_name'), ...array_column($matches, 'away_name')]);
    expect($names)->toContain('West Germany', 'Hungary', 'Switzerland')
        ->and($names)->not->toContain('Germany');

    $final = worldCupMatch($matches, 'West Germany', 'Hungary');
    expect($final)->toMatchArray(['date' => '1954-07-04', 'score' => [3, 2], 'round' => 'Final'])
        ->and($final['goals'])->toHaveCount(5);

    expect(count(array_filter($matches, fn (array $match) => $match['et'] !== null)))->toBe(3)
        ->and(array_values(array_filter($matches, fn (array $match) => $match['et'] !== null))[0]['score'])->not->toBeNull();
});

it('reads the plain 1954 file, which has no goals', function () {
    $matches = worldCupMatches(1954, false);

    expect($matches)->toHaveCount(26)
        ->and(array_merge(...array_column($matches, 'goals')))->toBe([])
        ->and(array_column(array_filter($matches, fn (array $match) => $match['round'] === 'Final'), 'score'))->toBe([[2, 3]])
        ->and(array_column(array_filter($matches, fn (array $match) => $match['round'] === 'Final'), 'home_name'))->toBe(['Hungary']);
});

it('lists the line-ups for resolution: starters and bench of each side of each match', function () {
    $lineups = (new WorldCupReader)->lineups(worldCupFile(2022, true), Datasets::OPENFOOTBALL_WORLDCUP, WORLD_CUP_SHA, '2022/worldcup-full.json');

    expect($lineups)->toHaveCount(128)
        ->and($lineups[0])->toMatchArray([
            'match' => 'openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:2022/worldcup-full.json#/matches/0',
            'side' => 'home', 'team_name' => 'Qatar',
        ])
        ->and($lineups[0]['names'])->toContain('SAAD ALSHEEB', 'AKRAM AFIF')
        ->and($lineups[1])->toMatchArray(['side' => 'away', 'team_name' => 'Ecuador']);
});

it('leaves out a match that was not played and a goal it cannot read, and says so', function () {
    $json = json_encode(['name' => 'x', 'matches' => [
        ['round' => 'First round', 'date' => '1938-06-05', 'team1' => 'Sweden', 'team2' => 'Austria', 'status' => 'canceled'],
        ['round' => 'Final', 'date' => '1938-06-19', 'team1' => 'Italy', 'team2' => 'Hungary', 'score' => [4, 2],
            'goals1' => [['name' => 'Gino COLAUSSI', 'minute' => '5'], ['name' => 'X', 'minute' => 'a']],
            'goals2' => [['name' => 'Pal TITKOS', 'minute' => '6']]],
    ]], JSON_THROW_ON_ERROR);
    $reader = new WorldCupReader;
    $args = [$json, '1938', 'openfootball/worldcup.json', WORLD_CUP_SHA, '1938/worldcup-full.json'];

    $matches = $reader->parse(...$args);

    expect($matches)->toHaveCount(1)
        ->and($matches[0]['ref'])->toBe('openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:1938/worldcup-full.json#/matches/1')
        ->and($matches[0]['goals'])->toHaveCount(2)
        ->and($reader->skipped(...$args))->toBe([
            ['ref' => 'openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:1938/worldcup-full.json#/matches/0', 'reason' => 'status canceled'],
            ['ref' => 'openfootball/worldcup.json@516d3825c3bd23fdc298c4014e84bde78f2d4965:1938/worldcup-full.json#/matches/1/goals1/1', 'reason' => 'no name or minute'],
        ]);
});
