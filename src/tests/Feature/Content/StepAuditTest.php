<?php

use App\Content\Generation\FirstClueCounter;
use App\Content\Generation\StepAudit;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\CatalogueFixture;

// The Step by Step audit (#135): the measures of report() on hand-made items of the old and the new file format, the
// markdown tables, and the two checks against the synced catalogue.

afterEach(function () {
    CatalogueFixture::cleanup();
});

/**
 * A step; `keys` only when given (the new format).
 *
 * @param  list<string>|null  $keys
 * @return array<string, mixed>
 */
function sauStep(string $type, string $fact, string $text, ?array $keys = null, int $sources = 1): array
{
    $step = ['type' => $type, 'rank' => 1, 'fact' => $fact, 'text' => $text, 'sources' => array_fill(0, $sources, ['url' => 'https://www.wikidata.org/wiki/Q1', 'note' => 'Wikidata P54: q1$ABC, retrieved 2026-12-01'])];

    return $keys === null ? $step : [...$step, 'keys' => $keys];
}

/**
 * Seven distinct steps of an old-format item that violate nothing: no shared key, one source each.
 *
 * @return list<array<string, mixed>>
 */
function sauCleanOldSteps(): array
{
    return [
        sauStep('result', 'match:a', 'Beat Peru 2-0 at the 1930 FIFA World Cup'),
        sauStep('exit', 'edition:Q2', 'Went out at the 1934 FIFA World Cup'),
        sauStep('honour', 'edition:Q3', 'Won the 1938 FIFA World Cup'),
        sauStep('club', 'club:Q4', 'Home of Alpha'),
        sauStep('scorer', 'scorer:Q5', 'Bob scored 5 goals for them'),
        sauStep('confederation', 'confederation', 'A member of UEFA'),
        sauStep('fifa_code', 'fifa_code', 'Its FIFA code is AAA'),
    ];
}

/**
 * @param  list<array<string, mixed>>  $steps
 * @return array<string, mixed>
 */
function sauItem(string $kind, array $steps, int $difficulty = 1, string $key = 'x-q1'): array
{
    return ['key' => $key, 'kind' => $kind, 'answer' => 'Q1', 'name' => 'A', 'extra_aliases' => [], 'difficulty' => $difficulty, 'tags' => [], 'steps' => $steps];
}

/** @return array<string, mixed> the counts of one kind */
function sauRow(array $items, string $kind, int $max = 1): array
{
    return StepAudit::report($items, $max)['kinds'][$kind];
}

it('counts puzzles, difficulty and clue types per kind and keeps every kind in the report', function () {
    $items = [
        sauItem('nation', sauCleanOldSteps(), 2, 'nation-q1'),
        sauItem('nation', sauCleanOldSteps(), 3, 'nation-q2'),
        sauItem('club', sauCleanOldSteps(), 1, 'club-q3'),
    ];

    $report = StepAudit::report($items);

    expect(array_keys($report['kinds']))->toBe(['player', 'club', 'nation', 'stadium', 'competition'])
        ->and($report['kinds']['nation']['puzzles'])->toBe(2)
        ->and($report['kinds']['club']['puzzles'])->toBe(1)
        ->and($report['kinds']['player']['puzzles'])->toBe(0)
        ->and($report['kinds']['nation']['difficulty'])->toBe([1 => 0, 2 => 1, 3 => 1])
        ->and($report['kinds']['nation']['types']['fifa_code'])->toBe(2)
        ->and($report['violations'])->toBe([]);
});

it('finds a first clue that is a bare born, position, capacity or caps clue', function (string $type) {
    $steps = sauCleanOldSteps();
    $steps[0] = sauStep($type, $type, 'A bare first clue');

    expect(sauRow([sauItem('player', $steps)], 'player')['bare_first'])->toBe(1)
        ->and(StepAudit::report([sauItem('player', $steps)])['violations'])->toContain("x-q1: bare_first: step 1 is $type");
})->with(['born', 'position', 'capacity', 'caps']);

it('does not count a bare type in a later step or another type as first', function () {
    $steps = sauCleanOldSteps();
    $steps[3] = sauStep('born', 'born', 'Born in 1987');

    expect(sauRow([sauItem('player', $steps)], 'player')['bare_first'])->toBe(0);
});

it('finds two steps that state one fact, and none when the facts differ or are empty', function () {
    $steps = sauCleanOldSteps();
    $steps[1] = sauStep('exit', 'club:Q4', 'Went out at the 1934 FIFA World Cup');

    $row = sauRow([sauItem('nation', $steps)], 'nation');
    expect($row['shared_fact'])->toBe(1)
        ->and(StepAudit::report([sauItem('nation', $steps)])['violations'])->toContain('x-q1: shared_fact: steps 2 and 4 state club:Q4');

    $steps[1] = sauStep('exit', '', 'Went out at the 1934 FIFA World Cup');
    $steps[2] = sauStep('honour', '', 'Won the 1938 FIFA World Cup');
    expect(sauRow([sauItem('nation', $steps)], 'nation')['shared_fact'])->toBe(0)
        ->and(sauRow([sauItem('nation', sauCleanOldSteps())], 'nation')['shared_fact'])->toBe(0);
});

it('derives the keys of an old player step from its type, fact and text', function () {
    $keys = fn (string $type, string $fact, string $text): array => StepAudit::keysOf(sauStep($type, $fact, $text), 'player');

    expect($keys('club', 'club:Q7156', 'Played for Barcelona from 2004 to 2021'))->toBe(['entity:Q7156'])
        ->and($keys('league_goals', 'league_goals:Q7156', 'Scored 63 league goals for Barcelona'))->toBe(['entity:Q7156'])
        ->and($keys('caps', 'caps:Q79800', 'Won 208 caps for Argentina'))->toBe(['entity:~Argentina'])
        ->and($keys('nt_goals', 'nt_goals:Q79800', 'Scored 37 goals for Argentina'))->toBe(['entity:~Argentina'])
        ->and($keys('title', 'title:Q284163', 'Won the 2022 FIFA World Cup with Argentina'))->toBe(['edition:~2022 FIFA World Cup', 'entity:~Argentina'])
        ->and($keys('shirt', 'edition:Q37285', 'Wore number 19 at the 2006 FIFA World Cup'))->toBe(['edition:~2006 FIFA World Cup'])
        ->and($keys('tournament_goals', 'edition:Q22669', 'Scored 1 goal at the 2012 UEFA European Championship'))->toBe(['edition:~2012 UEFA European Championship'])
        ->and($keys('born', 'born', 'Born in 1987'))->toBe([])
        ->and($keys('position', 'position', 'Played as a forward'))->toBe([]);
});

it('derives the keys of an old club, nation, stadium and competition step', function () {
    $keys = fn (string $kind, string $type, string $fact, string $text): array => StepAudit::keysOf(sauStep($type, $fact, $text), $kind);

    expect($keys('club', 'player', 'player:Q185081', 'Marco Materazzi played for them from 2001 to 2011'))->toBe(['entity:Q185081'])
        ->and($keys('club', 'honour', 'edition:Q1675095', 'Won the 1919-20 Serie A'))->toBe(['edition:~1919-20 Serie A'])
        ->and($keys('club', 'founded', 'founded', 'Founded in 1908'))->toBe([])
        ->and($keys('nation', 'appearance', 'edition:Q101730', 'Played at the 1998 FIFA World Cup'))->toBe(['edition:~1998 FIFA World Cup'])
        ->and($keys('nation', 'result', 'match:x', 'Beat Denmark 3-1 at the 2010 FIFA World Cup'))->toBe(['entity:~Denmark', 'edition:~2010 FIFA World Cup'])
        ->and($keys('nation', 'scorer', 'scorer:Q310598', 'Marcus Tulio Tanaka scored 8 goals for them'))->toBe(['entity:Q310598'])
        ->and($keys('stadium', 'club', 'club:Q18744', 'Home of West Bromwich Albion F.C.'))->toBe(['entity:Q18744'])
        ->and($keys('stadium', 'club_founded', 'club_founded:Q18744', 'Home of a club founded in 1878'))->toBe([])
        ->and($keys('stadium', 'nation', 'nation:Q21', 'Located in England'))->toBe(['entity:Q21', 'place'])
        ->and($keys('stadium', 'city', 'city', 'Located in West Bromwich'))->toBe(['place'])
        ->and($keys('stadium', 'confederation', 'confederation', 'Located in a UEFA country'))->toBe(['place'])
        ->and($keys('stadium', 'capacity', 'capacity', 'Holds 26,445 spectators'))->toBe([])
        ->and($keys('competition', 'entrant', 'entrant:Q19482', 'Wimbledon F.C. played in it in 1992-93'))->toBe(['entity:~Wimbledon F.C.', 'edition:~1992-93'])
        ->and($keys('competition', 'result', 'match:y', 'Newcastle United F.C. beat Swindon Town F.C. 7-1 in it in 1993-94'))
        ->toBe(['entity:~Newcastle United F.C.', 'entity:~Swindon Town F.C.', 'edition:~1993-94'])
        ->and($keys('competition', 'winners', 'winner:Q19446', 'Won by Blackburn Rovers F.C. in 1994-95'))->toBe(['entity:~Blackburn Rovers F.C.', 'edition:~1994-95']);
});

it('reads the keys of a new step as stored', function () {
    $step = sauStep('shirt', 'edition:Q2', 'Wore number 6 for Italy at the 2020 UEFA European Championship', ['edition:Q2', 'entity:Q38']);

    expect(StepAudit::keysOf($step, 'player'))->toBe(['edition:Q2', 'entity:Q38']);
});

it('counts the pairs of old steps that name the same entity or edition', function () {
    // Messi: caps for Argentina and a title with Argentina name one nation; Depay: goals for and a spell at one club.
    $steps = [
        sauStep('born', 'born', 'Born in 1987'),
        sauStep('caps', 'caps:Q79800', 'Won 208 caps for Argentina'),
        sauStep('title', 'title:Q284163', 'Won the 2022 FIFA World Cup with Argentina'),
        sauStep('shirt', 'edition:Q1', 'Wore number 10 at the 2022 FIFA World Cup'),
        sauStep('club', 'club:Q704', 'Played for Olympique Lyonnais from 2017 to 2021'),
        sauStep('league_goals', 'league_goals:Q704', 'Scored 63 league goals for Olympique Lyonnais'),
        sauStep('position', 'position', 'Played as a forward'),
    ];

    $row = sauRow([sauItem('player', $steps)], 'player');

    // caps+title (Argentina), title+shirt (the edition), club+league_goals (the club)
    expect($row['same_entity'])->toBe(2)
        ->and($row['same_edition'])->toBe(1)
        ->and($row['shared_key'])->toBe(3)
        ->and($row['contained'])->toBe(2);
});

it('counts a clue whose keys hold another clue\'s as contained, an equal set as shared only', function () {
    $steps = [
        sauStep('title', 'title:Q1', 'Won the 2022 FIFA World Cup with Argentina', ['edition:Q1', 'entity:Q2']),
        sauStep('shirt', 'edition:Q1', 'Wore number 10 for Argentina at the 2022 FIFA World Cup', ['edition:Q1', 'entity:Q2']),
        sauStep('final_goal', 'final_goal:Q1', 'Scored in the final of the 2022 FIFA World Cup', ['edition:Q1']),
        sauStep('born', 'born', 'Born in 1987', []),
        sauStep('position', 'position', 'Played as a forward', []),
        sauStep('club', 'club:Q9', 'Played for Barcelona from 2004 to 2021', ['entity:Q9']),
        sauStep('caps', 'caps:Q3', 'Won 5 caps for Italy', ['entity:Q3']),
    ];

    $row = sauRow([sauItem('player', $steps)], 'player');

    // title+shirt share both keys (equal sets), title+final_goal and shirt+final_goal (the edition) are contained
    expect($row['shared_key'])->toBe(3)
        ->and($row['contained'])->toBe(2)
        ->and($row['same_edition'])->toBe(3)
        ->and($row['same_entity'])->toBe(1);
});

it('is clean when no two steps share a key and each has exactly one source', function () {
    $steps = [
        sauStep('shirt', 'edition:Q1', 'Wore number 6 for Italy at the 2020 UEFA European Championship', ['edition:Q1', 'entity:Q38']),
        sauStep('final_goal', 'final_goal:Q2', 'Scored in the final of the 2022 FIFA World Cup', ['edition:Q2']),
        sauStep('two_clubs', 'two_clubs:Q3:Q4', 'Played for A and B in 2010', ['entity:Q3', 'entity:Q4']),
        sauStep('club', 'club:Q5', 'Played for C from 2011 to 2012', ['entity:Q5']),
        sauStep('born', 'born', 'Born in 1987', []),
        sauStep('position', 'position', 'Played as a forward', []),
        sauStep('best_club', 'club:Q6', 'Played for D from 2013 to 2014', ['entity:Q6']),
    ];

    $report = StepAudit::report([sauItem('player', $steps)]);

    expect($report['violations'])->toBe([])
        ->and(array_sum(array_map(fn (string $measure): int => $report['kinds']['player'][$measure], ['bare_first', 'shared_fact', 'shared_key', 'contained', 'same_edition', 'same_entity', 'locations', 'over_type', 'not_seven', 'not_one_source'])))->toBe(0);
});

it('counts a stadium puzzle with more than one location clue', function () {
    $steps = [
        sauStep('club_stage', 'x1', 'Home of a finalist of the 2022 FIFA World Cup', ['edition:Q1']),
        sauStep('opened', 'opened', 'Opened in 1900', []),
        sauStep('capacity', 'capacity', 'Holds 5 spectators', []),
        sauStep('place', 'place', 'Located in Leeds, England', ['place', 'entity:Q21']),
        sauStep('club', 'club:Q9', 'Home of Alpha', ['entity:Q9']),
        sauStep('in_use', 'in_use', 'A home ground since 1950', []),
        sauStep('former_club', 'former_club:Q8', 'Former home of Beta', ['entity:Q8']),
    ];
    $two = $steps;
    $two[1] = sauStep('city', 'city', 'Located in Leeds', ['place']);

    expect(sauRow([sauItem('stadium', $steps)], 'stadium')['locations'])->toBe(0)
        ->and(sauRow([sauItem('stadium', $two)], 'stadium')['locations'])->toBe(1)
        ->and(sauRow([sauItem('stadium', $two)], 'stadium')['shared_key'])->toBe(1);

    // old format: confederation, nation and city of a stadium
    $old = [
        sauStep('capacity', 'capacity', 'Holds 5 spectators'),
        sauStep('opened', 'opened', 'Opened in 1900'),
        sauStep('confederation', 'confederation', 'Located in a UEFA country'),
        sauStep('nation', 'nation:Q21', 'Located in England'),
        sauStep('city', 'city', 'Located in Leeds'),
        sauStep('club', 'club:Q9', 'Home of Alpha'),
        sauStep('club_founded', 'club_founded:Q9', 'Home of a club founded in 1878'),
    ];
    expect(sauRow([sauItem('stadium', $old)], 'stadium')['locations'])->toBe(1);
});

it('counts a puzzle with more clues of one type than the cap', function () {
    $steps = sauCleanOldSteps();
    $steps[1] = sauStep('result', 'match:b', 'Beat Chile 1-0 at the 1950 FIFA World Cup');

    expect(sauRow([sauItem('nation', $steps)], 'nation', 1)['over_type'])->toBe(1)
        ->and(sauRow([sauItem('nation', $steps)], 'nation', 2)['over_type'])->toBe(0)
        ->and(sauRow([sauItem('nation', sauCleanOldSteps())], 'nation', 1)['over_type'])->toBe(0)
        ->and(StepAudit::report([sauItem('nation', $steps)], 1)['violations'])->toContain('x-q1: over_type: 2 clues of type result, at most 1');
});

it('counts puzzles without seven steps and steps without exactly one source', function () {
    $short = array_slice(sauCleanOldSteps(), 0, 6);
    $steps = sauCleanOldSteps();
    $steps[2] = sauStep('honour', 'edition:Q3', 'Won the 1938 FIFA World Cup', null, 2);
    $steps[4] = sauStep('scorer', 'scorer:Q5', 'Bob scored 5 goals for them', null, 0);

    $report = StepAudit::report([sauItem('nation', $short, 1, 'nation-q1'), sauItem('nation', $steps, 1, 'nation-q2')]);

    expect($report['kinds']['nation']['not_seven'])->toBe(1)
        ->and($report['kinds']['nation']['not_one_source'])->toBe(1)
        ->and($report['violations'])->toContain('nation-q1: not_seven: 6 steps')
        ->and($report['violations'])->toContain('nation-q2: not_one_source: step 3 has 2 sources')
        ->and($report['violations'])->toContain('nation-q2: not_one_source: step 5 has 0 sources');
});

it('counts the uses of a shirt number at a World Cup, with or without the nation', function () {
    $steps = sauCleanOldSteps();
    $steps[0] = sauStep('shirt', 'edition:Q1', 'Wore number 19 at the 2006 FIFA World Cup');
    $steps[1] = sauStep('shirt', 'edition:Q2', 'Wore number 10 for Argentina at the 2010 FIFA World Cup', ['edition:Q2']);
    $steps[2] = sauStep('shirt', 'edition:Q3', 'Wore number 6 at the 2020 UEFA European Championship');

    expect(sauRow([sauItem('player', $steps)], 'player')['shirt_world_cup'])->toBe(2);
});

it('reads a reference from a source note', function (string $note, ?string $ref) {
    expect(StepAudit::reference($note))->toBe($ref);
})->with([
    'statement' => ['Wikidata P54: q615$300F63AB-02C6, retrieved 2026-12-01', 'q615$300F63AB-02C6'],
    'file' => ['openfootball squad: openfootball/worldcup@25260b1d:more/2006_squads.txt#L637, retrieved 2026-12-02', 'openfootball/worldcup@25260b1d:more/2006_squads.txt#L637'],
    'one of many' => ['martj42/international_results goal: martj42/international_results@abc:results.csv#L9, retrieved 2026-12-02 (1 of 3 rows)', 'martj42/international_results@abc:results.csv#L9'],
    'column' => ['Wikidata P569: Q615', 'Q615'],
    'none' => ['no reference here', null],
]);

it('prints one table per measure with the five kinds and a total', function () {
    $before = StepAudit::report([sauItem('nation', sauCleanOldSteps(), 2, 'nation-q1'), sauItem('club', sauCleanOldSteps(), 1, 'club-q2')]);
    $markdown = StepAudit::markdown($before, null);

    expect($markdown)->toContain("### Puzzles\n\n| | Before |\n|---|---:|\n| player | 0 |\n| club | 1 |\n| nation | 1 |\n| stadium | 0 |\n| competition | 0 |\n| total | 2 |")
        ->and($markdown)->toContain('### Pairs of clues stating the same fact')
        ->and($markdown)->toContain('### Difficulty 2')
        ->and($markdown)->toContain('### Clue types')
        ->and($markdown)->toContain('| nation fifa_code | 1 |')
        ->and($markdown)->not->toContain('After');
});

it('prints Before and After side by side, with the types of either file', function () {
    $steps = sauCleanOldSteps();
    $steps[6] = sauStep('final_goal', 'final_goal:Q1', 'Scored in the final of the 2022 FIFA World Cup', ['edition:Q1']);
    $before = StepAudit::report([sauItem('nation', sauCleanOldSteps(), 1, 'nation-q1'), sauItem('nation', sauCleanOldSteps(), 1, 'nation-q2')]);
    $after = StepAudit::report([sauItem('nation', $steps, 1, 'nation-q3')]);
    $markdown = StepAudit::markdown($before, $after);

    expect($markdown)->toContain("### Puzzles\n\n| | Before | After |\n|---|---:|---:|\n| player | 0 | 0 |\n| club | 0 | 0 |\n| nation | 2 | 1 |")
        ->and($markdown)->toContain('| total | 2 | 1 |')
        ->and($markdown)->toContain('| nation fifa_code | 2 | 0 |')
        ->and($markdown)->toContain('| nation final_goal | 0 | 1 |');
});

/** Syncs three made-up stadiums (opened 1923 twice, 1950 once) and one club at the first. */
function sauSync(): void
{
    $stadium = fn (string $qid, string $name, int $opened) => [
        'qid' => $qid, 'name' => $name, 'nation' => null, 'city' => null, 'capacity' => 900, 'opened_year' => $opened, 'sitelinks' => 60,
    ];
    $lines = [
        'nations' => [],
        'stadiums' => [$stadium('Q990600', 'Grand Bowl', 1923), $stadium('Q990601', 'Shared Ground', 1923), $stadium('Q990602', 'Split Park', 1950)],
        'clubs' => [[
            'qid' => 'Q990400', 'name' => 'Rovers', 'nation' => null, 'city' => null, 'founded_year' => 1901,
            'stadiums' => [['stadium' => 'Q990600', 'from_year' => 1950, 'to_year' => null]], 'sitelinks' => 10,
        ]],
    ];
    $dir = CatalogueFixture::make(array_map(fn (array $rows) => fn () => $rows, $lines), from: '../empty');
    test()->artisan('catalogue:sync', ['--path' => $dir, '--force' => true])->assertSuccessful();
}

/** @return array<string, mixed> a stadium puzzle whose first clue counts the stadiums opened in a year */
function sauFirstItem(string $key, int $year, int $candidates): array
{
    $item = sauItem('stadium', sauCleanOldSteps(), 1, $key);
    $item['first'] = ['match' => ['rule' => 'opened', 'year' => $year], 'candidates' => $candidates];

    return $item;
}

it('recounts the first clue of every item against the catalogue', function () {
    sauSync();
    $counter = new FirstClueCounter;

    expect(StepAudit::firstClues([sauFirstItem('stadium-q1', 1923, 2), sauFirstItem('stadium-q2', 1950, 1)], $counter, 5))->toBe([])
        ->and(StepAudit::firstClues([sauFirstItem('stadium-q1', 1923, 1)], $counter, 5))->toBe(['stadium-q1: first: counted 2, stored 1'])
        ->and(StepAudit::firstClues([sauFirstItem('stadium-q1', 1923, 2)], $counter, 1))->toBe(['stadium-q1: first: counted 2, more than 1'])
        ->and(StepAudit::firstClues([sauFirstItem('stadium-q1', 1800, 0)], $counter, 5))->toBe([]);
});

it('reports an item without a first clue, or with a rule the counter lacks', function () {
    sauSync();
    $unknown = sauFirstItem('stadium-q3', 1923, 1);
    $unknown['first']['match']['rule'] = 'no_such_rule';

    $violations = StepAudit::firstClues([sauItem('stadium', sauCleanOldSteps(), 1, 'stadium-q2'), $unknown], new FirstClueCounter, 5);

    expect($violations)->toHaveCount(2)
        ->and($violations[0])->toBe('stadium-q2: first: missing or malformed')
        ->and($violations[1])->toStartWith('stadium-q3: first: ');
});

it('finds a source whose catalogue row is conflicting, in either source reference', function () {
    sauSync();
    $table = DB::table('club_stadiums');
    expect($table->count())->toBe(1);

    $item = sauItem('stadium', sauCleanOldSteps(), 1, 'stadium-q1');
    $item['steps'][3]['sources'][0]['note'] = 'Wikidata P115: q990400$AAA, retrieved 2026-12-01';
    $item['steps'][4]['sources'][0]['note'] = 'Wikidata P115: q990400$BBB, retrieved 2026-12-01 (1 of 2 rows)';

    expect(StepAudit::conflicting([$item]))->toBe([]);

    DB::table('club_stadiums')->update(['source_ref' => 'q990400$AAA', 'second_source_ref' => 'q990400$BBB', 'confirmation' => 'confirmed']);
    expect(StepAudit::conflicting([$item]))->toBe([]);

    DB::table('club_stadiums')->update(['confirmation' => 'single']);
    expect(StepAudit::conflicting([$item]))->toBe([]);

    DB::table('club_stadiums')->update(['confirmation' => 'conflicting']);
    expect(StepAudit::conflicting([$item]))->toBe([
        'stadium-q1 step 4: conflicting: club_stadiums row q990400$AAA',
        'stadium-q1 step 5: conflicting: club_stadiums row q990400$BBB',
    ]);
});
