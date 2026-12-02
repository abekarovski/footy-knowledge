<?php

use App\Catalogue\Fetch\Openfootball\SquadsReader;
use App\Content\Drafting\Datasets;

/*
 * SquadsReader on the recorded openfootball/worldcup squads (more/2022_squads.txt, more/1954_squads.txt) and
 * openfootball/euro squads (Germany 2021 and 2024), whole files, byte for byte, at the pinned commits.
 */

/**
 * @return list<array<string, mixed>>
 */
function squadLines(string $repo, string $path, string $competition, string $season): array
{
    return (new SquadsReader)->parse(
        (string) file_get_contents(__DIR__.'/../../../Fixtures/catalogue/openfootball/'.$repo.'/'.$path),
        $competition, $season, 'openfootball/'.$repo, Datasets::SHAS['openfootball/'.$repo], $path,
    );
}

it('reads the 2022 World Cup squads: shirt, name, position and birth date of every player of 32 teams', function () {
    $lines = squadLines('worldcup', 'more/2022_squads.txt', 'world_cup', '2022');

    expect($lines)->toHaveCount(831)
        ->and(array_unique(array_column($lines, 'team_name')))->toHaveCount(32)
        ->and($lines[0])->toBe([
            'competition' => 'world_cup', 'season' => '2022', 'team_name' => 'Senegal', 'name' => 'Seny DIENG',
            'shirt' => 1, 'position' => 'GK', 'born' => '1994-11-23',
            'ref' => 'openfootball/worldcup@25260b1d629c74ade80b5724b0b7e21cd1104458:more/2022_squads.txt#L5',
        ]);

    $germany = array_values(array_filter($lines, fn (array $line) => $line['team_name'] === 'Germany'));
    $fuellkrug = array_values(array_filter($germany, fn (array $line) => $line['name'] === 'Niclas FUELLKRUG'));
    expect($germany)->toHaveCount(26)
        ->and($fuellkrug)->toHaveCount(1)
        ->and($fuellkrug[0])->toMatchArray(['shirt' => 9, 'position' => 'FW', 'born' => '1993-02-09']);
});

it('leaves out the managers of a World Cup squads file and says so', function () {
    $reader = new SquadsReader;
    $text = (string) file_get_contents(__DIR__.'/../../../Fixtures/catalogue/openfootball/worldcup/more/2022_squads.txt');
    $skipped = $reader->skipped($text, 'world_cup', '2022', 'openfootball/worldcup', Datasets::SHAS['openfootball/worldcup'], 'more/2022_squads.txt');

    expect($skipped)->toHaveCount(32)
        ->and($skipped[0])->toBe(['ref' => 'openfootball/worldcup@25260b1d629c74ade80b5724b0b7e21cd1104458:more/2022_squads.txt#L35', 'reason' => 'manager'])
        ->and(array_unique(array_column($skipped, 'reason')))->toBe(['manager']);
});

it('reads the 1954 squads, which have shirt numbers and "West Germany"', function () {
    $lines = squadLines('worldcup', 'more/1954_squads.txt', 'world_cup', '1954');
    $teams = array_unique(array_column($lines, 'team_name'));

    expect($teams)->toHaveCount(16)
        ->and($teams)->toContain('West Germany', 'Hungary', 'Turkey')
        ->and($lines[0])->toMatchArray(['team_name' => 'Turkey', 'name' => 'Turgay SEREN', 'shirt' => 1, 'position' => 'GK', 'born' => '1932-05-15']);
});

it('reads a Euro squad file: one team from the title, the birth year as year precision', function () {
    $lines = squadLines('euro', '2024--germany/squads/germany.txt', 'euro', '2024');

    expect($lines)->toHaveCount(26)
        ->and(array_unique(array_column($lines, 'team_name')))->toBe(['Germany'])
        ->and($lines[0])->toBe([
            'competition' => 'euro', 'season' => '2024', 'team_name' => 'Germany', 'name' => 'Manuel Neuer',
            'shirt' => 1, 'position' => 'GK', 'born' => '1986',
            'ref' => 'openfootball/euro@88d150a6c8db43925ea327b87e990f653c999b11:2024--germany/squads/germany.txt#L5',
        ]);

    $names = array_column($lines, 'name');
    expect($names)->toContain('Niclas Füllkrug', 'İlkay Gündoğan', 'Marc-André ter Stegen');

    $euro2021 = squadLines('euro', '2021--europe/squads/germany.txt', 'euro', '2021');
    expect($euro2021)->toHaveCount(26)
        ->and($euro2021[1])->toMatchArray(['name' => 'Bernd Leno', 'shirt' => 12, 'born' => '1992']);
});

it('reads the layouts of the early editions: no shirt number, no birth date, an unknown position', function () {
    $text = "= World Cup 1930    # 13 Teams\n\n== USA     # 16 Players\n\n   Jimmy DOUGLAS,                 GK,  b. 1898/01/12\n   Jose FLORES,                   ?,             \n   -, Ralph TRACY,                DF,  b. 1904\n   Bad Line\n";
    $reader = new SquadsReader;
    $args = [$text, 'world_cup', '1930', 'openfootball/worldcup', str_repeat('d', 40), 'more/1930_squads.txt'];

    $lines = $reader->parse(...$args);

    expect($lines)->toHaveCount(3)
        ->and($lines[0])->toMatchArray(['team_name' => 'USA', 'name' => 'Jimmy DOUGLAS', 'shirt' => null, 'position' => 'GK', 'born' => '1898-01-12'])
        ->and($lines[1])->toMatchArray(['name' => 'Jose FLORES', 'shirt' => null, 'position' => null, 'born' => null])
        ->and($lines[2])->toMatchArray(['name' => 'Ralph TRACY', 'shirt' => null, 'position' => 'DF', 'born' => '1904'])
        ->and($reader->skipped(...$args))->toBe([['ref' => 'openfootball/worldcup@'.str_repeat('d', 40).':more/1930_squads.txt#L8', 'reason' => 'unreadable line: Bad Line']]);
});

it('strips the country code of a header and keeps a line before any header without a team', function () {
    $text = "== Austria (AUT)   # 22 players\n\n   1, Kurt Schmied,   GK,  b. 1926/05/12\n";

    $lines = (new SquadsReader)->parse($text, 'world_cup', '1954', 'openfootball/worldcup', str_repeat('d', 40), 'p');

    expect($lines[0]['team_name'])->toBe('Austria');

    $headless = (new SquadsReader)->parse("   1, Kurt Schmied,   GK,  b. 1926/05/12\n", 'world_cup', '1954', 'openfootball/worldcup', str_repeat('d', 40), 'p');
    expect($headless[0]['team_name'])->toBeNull();
});

it('reads a squads file with Windows line endings the same as one with Unix line endings', function () {
    $unix = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__.'/../../../Fixtures/catalogue/openfootball/worldcup/more/2022_squads.txt'));
    $reader = new SquadsReader;
    $args = ['world_cup', '2022', 'openfootball/worldcup', Datasets::SHAS['openfootball/worldcup'], 'more/2022_squads.txt'];

    expect($reader->parse(str_replace("\n", "\r\n", $unix), ...$args))->toBe($reader->parse($unix, ...$args))->toHaveCount(831);
});
