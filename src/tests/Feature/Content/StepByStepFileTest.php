<?php

use App\Content\Generation\StepByStepFile;
use Database\Seeders\ContentPackSeeder;
use Illuminate\Support\Facades\File;
use Tests\Fixtures\ContentPackFixture;

// The generated Step by Step puzzles (database/content/step-by-step-generated.json): reading, checking and writing.

afterEach(function () {
    foreach (glob(sys_get_temp_dir().'/footy-sbs-file-*') ?: [] as $dir) {
        File::deleteDirectory($dir);
    }
    ContentPackFixture::cleanup();
});

/** A temp directory whose generated file holds $content; without a file when $content is null. */
function sbsFileDir(?string $content): string
{
    $dir = sys_get_temp_dir().'/footy-sbs-file-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($dir);
    if ($content !== null) {
        File::put($dir.'/'.StepByStepFile::FILE, $content);
    }

    return $dir;
}

/** A rule of FirstClueCounter::RULES that counts each kind. */
const SBS_FILE_RULES = ['player' => 'shirt', 'club' => 'founded', 'nation' => 'host', 'stadium' => 'opened', 'competition' => 'winner'];

/**
 * A valid item of the generated file.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function sbsFileItem(string $kind = 'player', string $qid = 'Q900001', string $name = 'Fixture Player 1', array $changes = []): array
{
    return [...[
        'key' => $kind.'-'.mb_strtolower($qid),
        'kind' => $kind,
        'answer' => $qid,
        'name' => $name,
        'extra_aliases' => [],
        'difficulty' => 2,
        'tags' => [$qid],
        'first' => ['match' => ['rule' => SBS_FILE_RULES[$kind], 'year' => 1900], 'candidates' => 2],
        'steps' => array_map(fn (int $i) => [
            'type' => "type$i",
            'rank' => $i,
            'fact' => "fact:$i",
            'keys' => $i === 7 ? [] : ['entity:Q'.(5000 + $i)],
            'text' => "Clue $i about $qid",
            'sources' => [['url' => "https://www.wikidata.org/wiki/$qid", 'note' => "Wikidata P569: $qid"]],
        ], range(1, 7)),
    ], ...$changes];
}

/**
 * The generated file with these items.
 *
 * @param  list<mixed>  $items
 */
function sbsFileOf(array $items): StepByStepFile
{
    return StepByStepFile::load(sbsFileDir(json_encode($items, JSON_THROW_ON_ERROR)));
}

/**
 * The errors of the valid item after $change.
 *
 * @param  Closure(array<string, mixed>): array<string, mixed>  $change
 * @return list<string>
 */
function sbsFileErrors(Closure $change): array
{
    return sbsFileOf([$change(sbsFileItem())])->errors();
}

it('is configured to the empty fixture file in tests, never the committed one', function () {
    $file = StepByStepFile::load((string) config('content.generated_path'));

    expect(config('content.generated_path'))->toBe(base_path('tests/Fixtures/generated/empty'))
        ->and(StepByStepFile::FILE)->toBe('step-by-step-generated.json')
        ->and($file->errors())->toBe([])
        ->and($file->items())->toBe([]);
});

it('reads a valid file with no error', function () {
    $items = [sbsFileItem(), sbsFileItem('club', 'Q700001', 'Fixture Club', ['extra_aliases' => ['Fixture'], 'difficulty' => 3, 'tags' => ['Q700001', 'Q800001']])];
    $file = sbsFileOf($items);

    expect($file->errors())->toBe([])
        ->and($file->items())->toBe($items);
});

it('reports a missing file', function () {
    $file = StepByStepFile::load(sbsFileDir(null));

    expect($file->errors())->toBe(['step-by-step-generated.json: missing'])
        ->and($file->items())->toBe([]);
});

it('reports a file that is not a JSON list', function (string $content) {
    $file = StepByStepFile::load(sbsFileDir($content));

    expect($file->errors())->toBe(['step-by-step-generated.json: is not a JSON list'])
        ->and($file->items())->toBe([]);
})->with(['an object' => '{"a": 1}', 'an empty object' => '{}', 'a text' => '"x"', 'no JSON' => 'nonsense', 'a cut off list' => '[{"key": ', 'nothing' => '']);

it('reports an item whose key is not <kind>-q<number>', function (mixed $item, string $shown) {
    expect(sbsFileOf([sbsFileItem(), $item])->errors())->toBe(["step-by-step-generated.json: item 2 key $shown is not <kind>-q<number>"]);
})->with([
    'no object' => ['x', 'null'],
    'no key' => [['kind' => 'player'], 'null'],
    'a number' => [['key' => 5], '5'],
    'an unknown kind' => [['key' => 'person-q1'], '"person-q1"'],
    'a leading zero' => [['key' => 'player-q01'], '"player-q01"'],
    'a capital Q' => [['key' => 'player-Q1'], '"player-Q1"'],
    'a trailing newline' => [['key' => "player-q1\n"], '"player-q1\n"'],
    'a pack key' => [['key' => 'ajax'], '"ajax"'],
]);

it('reports a key listed twice', function () {
    $second = sbsFileItem(changes: ['steps' => sbsFileItem('player', 'Q5')['steps']]);

    expect(sbsFileOf([sbsFileItem(), $second])->errors())->toBe(['step-by-step-generated.json: "player-q900001" is listed twice']);
});

it('reports a broken item field', function (Closure $change, string $error) {
    expect(sbsFileErrors($change))->toBe(['step-by-step-generated.json: "player-q900001" '.$error]);
})->with([
    'another kind' => [fn (array $i) => [...$i, 'kind' => 'club'], 'kind "club" does not match its key'],
    'no kind' => [fn (array $i) => array_diff_key($i, ['kind' => 0]), 'kind null does not match its key'],
    'another answer' => [fn (array $i) => [...$i, 'answer' => 'Q5'], 'answer "Q5" does not match its key'],
    'no answer' => [fn (array $i) => array_diff_key($i, ['answer' => 0]), 'answer null does not match its key'],
    'no name' => [fn (array $i) => array_diff_key($i, ['name' => 0]), 'needs a name'],
    'a blank name' => [fn (array $i) => [...$i, 'name' => '  '], 'needs a name'],
    'a number as name' => [fn (array $i) => [...$i, 'name' => 5], 'needs a name'],
    'no extra aliases' => [fn (array $i) => array_diff_key($i, ['extra_aliases' => 0]), 'extra_aliases must be a list of texts'],
    'a text as extra aliases' => [fn (array $i) => [...$i, 'extra_aliases' => 'x'], 'extra_aliases must be a list of texts'],
    'a number among the extra aliases' => [fn (array $i) => [...$i, 'extra_aliases' => ['a', 5]], 'extra_aliases must be a list of texts'],
    'a blank extra alias' => [fn (array $i) => [...$i, 'extra_aliases' => ['']], 'extra_aliases must be a list of texts'],
    'extra aliases that are no list' => [fn (array $i) => [...$i, 'extra_aliases' => ['a' => 'b']], 'extra_aliases must be a list of texts'],
    'no difficulty' => [fn (array $i) => array_diff_key($i, ['difficulty' => 0]), 'needs a difficulty'],
    'a null difficulty' => [fn (array $i) => [...$i, 'difficulty' => null], 'needs a difficulty'],
    'difficulty 0' => [fn (array $i) => [...$i, 'difficulty' => 0], 'difficulty 0 is not 1, 2 or 3'],
    'difficulty 4' => [fn (array $i) => [...$i, 'difficulty' => 4], 'difficulty 4 is not 1, 2 or 3'],
    'a text as difficulty' => [fn (array $i) => [...$i, 'difficulty' => '1'], 'difficulty "1" is not 1, 2 or 3'],
    'a fraction as difficulty' => [fn (array $i) => [...$i, 'difficulty' => 1.5], 'difficulty 1.5 is not 1, 2 or 3'],
    'no tags' => [fn (array $i) => array_diff_key($i, ['tags' => 0]), 'needs tags'],
    'an empty tag list' => [fn (array $i) => [...$i, 'tags' => []], 'needs tags'],
    'a text as tags' => [fn (array $i) => [...$i, 'tags' => 'Q900001'], 'needs tags'],
    'tags that are no list' => [fn (array $i) => [...$i, 'tags' => ['a' => 'Q900001']], 'needs tags'],
    'a tag that is no QID' => [fn (array $i) => [...$i, 'tags' => ['Q900001', 'q5']], 'tag 2 is not a QID'],
    'a number as tag' => [fn (array $i) => [...$i, 'tags' => [7, 'Q900001']], 'tag 1 is not a QID'],
    'tags without the answer' => [fn (array $i) => [...$i, 'tags' => ['Q5']], 'tags must include the answer "Q900001"'],
    'a tag twice' => [fn (array $i) => [...$i, 'tags' => ['Q900001', 'Q5', 'Q5']], 'lists tag "Q5" twice'],
    'no steps' => [fn (array $i) => array_diff_key($i, ['steps' => 0]), 'needs exactly 7 steps'],
    'six steps' => [fn (array $i) => [...$i, 'steps' => array_slice($i['steps'], 0, 6)], 'needs exactly 7 steps'],
    'eight steps' => [fn (array $i) => [...$i, 'steps' => [...$i['steps'], [...$i['steps'][6], 'type' => 'type8', 'rank' => 8, 'fact' => 'fact:8', 'keys' => [], 'text' => 'Clue 8']]], 'needs exactly 7 steps'],
    'a step without a text' => [fn (array $i) => array_replace_recursive($i, ['steps' => [2 => ['text' => ' ']]]), 'step 3 needs a text'],
    'a step that is no object' => [fn (array $i) => [...$i, 'steps' => array_replace($i['steps'], [2 => [...$i['steps'][2], 'sources' => 'x']])], 'step 3 needs exactly one source'],
    'a step without sources' => [fn (array $i) => [...$i, 'steps' => array_replace($i['steps'], [1 => array_diff_key($i['steps'][1], ['sources' => 0])])], 'step 2 needs exactly one source'],
    'a step with an empty source list' => [fn (array $i) => [...$i, 'steps' => array_replace($i['steps'], [1 => [...$i['steps'][1], 'sources' => []]])], 'step 2 needs exactly one source'],
    'a step with two sources' => [fn (array $i) => [...$i, 'steps' => array_replace($i['steps'], [1 => [...$i['steps'][1], 'sources' => [...$i['steps'][1]['sources'], ...$i['steps'][1]['sources']]]])], 'step 2 needs exactly one source'],
    'an http source' => [fn (array $i) => array_replace_recursive($i, ['steps' => [1 => ['sources' => [['url' => 'http://example.org/a']]]]]), 'step 2 source 1 needs an https url and a note'],
    'a source without a url' => [fn (array $i) => [...$i, 'steps' => array_replace($i['steps'], [1 => [...$i['steps'][1], 'sources' => [['note' => 'x']]]])], 'step 2 source 1 needs an https url and a note'],
    'a source without a note' => [fn (array $i) => [...$i, 'steps' => array_replace($i['steps'], [1 => [...$i['steps'][1], 'sources' => [['url' => 'https://example.org/a']]]])], 'step 2 source 1 needs an https url and a note'],
    'a blank note' => [fn (array $i) => [...$i, 'steps' => array_replace($i['steps'], [1 => [...$i['steps'][1], 'sources' => [['url' => 'https://example.org/a', 'note' => '']]]])], 'step 2 source 1 needs an https url and a note'],
    'a source that is no object' => [fn (array $i) => [...$i, 'steps' => array_replace($i['steps'], [1 => [...$i['steps'][1], 'sources' => ['https://example.org/a']]])], 'step 2 source 1 needs an https url and a note'],
    'a step without a type' => [fn (array $i) => [...$i, 'steps' => array_replace($i['steps'], [2 => array_diff_key($i['steps'][2], ['type' => 0])])], 'step 3 needs a type'],
    'a blank type' => [fn (array $i) => array_replace_recursive($i, ['steps' => [2 => ['type' => ' ']]]), 'step 3 needs a type'],
    'a number as type' => [fn (array $i) => array_replace_recursive($i, ['steps' => [2 => ['type' => 4]]]), 'step 3 needs a type'],
    'a step without a fact' => [fn (array $i) => [...$i, 'steps' => array_replace($i['steps'], [2 => array_diff_key($i['steps'][2], ['fact' => 0])])], 'step 3 needs a fact'],
    'an empty fact' => [fn (array $i) => array_replace_recursive($i, ['steps' => [2 => ['fact' => '']]]), 'step 3 needs a fact'],
    'a step without a rank' => [fn (array $i) => [...$i, 'steps' => array_replace($i['steps'], [2 => array_diff_key($i['steps'][2], ['rank' => 0])])], 'step 3 needs a rank of 1 or more'],
    'rank 0' => [fn (array $i) => array_replace_recursive($i, ['steps' => [0 => ['rank' => 0]]]), 'step 1 needs a rank of 1 or more'],
    'a text as rank' => [fn (array $i) => array_replace_recursive($i, ['steps' => [2 => ['rank' => '3']]]), 'step 3 needs a rank of 1 or more'],
    'a rank that descends' => [fn (array $i) => array_replace_recursive($i, ['steps' => [3 => ['rank' => 2]]]), 'step 4 has rank 2 after rank 3'],
    'two steps of one type' => [fn (array $i) => array_replace_recursive($i, ['steps' => [0 => ['type' => 'x'], 2 => ['type' => 'x']]]), 'has 2 steps of type "x", at most 1'],
    'a step without keys' => [fn (array $i) => [...$i, 'steps' => array_replace($i['steps'], [2 => array_diff_key($i['steps'][2], ['keys' => 0])])], 'step 3 keys must be a list of place, edition:<QID> or entity:<QID>'],
    'keys that are no list' => [fn (array $i) => array_replace_recursive($i, ['steps' => [2 => ['keys' => ['a' => 'place']]]]), 'step 3 keys must be a list of place, edition:<QID> or entity:<QID>'],
    'a text as keys' => [fn (array $i) => array_replace_recursive($i, ['steps' => [2 => ['keys' => 'place']]]), 'step 3 keys must be a list of place, edition:<QID> or entity:<QID>'],
    'a key of another form' => [fn (array $i) => array_replace_recursive($i, ['steps' => [2 => ['keys' => ['club:Q5']]]]), 'step 3 keys must be a list of place, edition:<QID> or entity:<QID>'],
    'a key with a lower case q' => [fn (array $i) => array_replace_recursive($i, ['steps' => [2 => ['keys' => ['entity:q5']]]]), 'step 3 keys must be a list of place, edition:<QID> or entity:<QID>'],
    'a number as key' => [fn (array $i) => array_replace_recursive($i, ['steps' => [2 => ['keys' => [5]]]]), 'step 3 keys must be a list of place, edition:<QID> or entity:<QID>'],
    'a key twice in one step' => [fn (array $i) => array_replace_recursive($i, ['steps' => [2 => ['keys' => ['place', 'place']]]]), 'step 3 lists the key "place" twice'],
    'a key in two steps' => [fn (array $i) => array_replace_recursive($i, ['steps' => [1 => ['keys' => ['edition:Q5']], 4 => ['keys' => ['edition:Q5']]]]), 'steps 2 and 5 share the key "edition:Q5"'],
    'a location in two steps' => [fn (array $i) => array_replace_recursive($i, ['steps' => [0 => ['keys' => ['place']], 6 => ['keys' => ['place', 'entity:Q9']]]]), 'steps 1 and 7 share the key "place"'],
    'no first' => [fn (array $i) => array_diff_key($i, ['first' => 0]), 'needs first'],
    'a text as first' => [fn (array $i) => [...$i, 'first' => 'x'], 'needs first'],
    'a first that is no object' => [fn (array $i) => [...$i, 'first' => [3]], 'needs first'],
    'a first without a match' => [fn (array $i) => [...$i, 'first' => ['candidates' => 2]], 'first.match must be an object with a rule'],
    'a match that is no object' => [fn (array $i) => [...$i, 'first' => ['match' => ['shirt'], 'candidates' => 2]], 'first.match must be an object with a rule'],
    'a match without a rule' => [fn (array $i) => [...$i, 'first' => ['match' => ['year' => 1900], 'candidates' => 2]], 'first.match must be an object with a rule'],
    'a number as rule' => [fn (array $i) => [...$i, 'first' => ['match' => ['rule' => 5], 'candidates' => 2]], 'first.match must be an object with a rule'],
    'an unknown rule' => [fn (array $i) => [...$i, 'first' => ['match' => ['rule' => 'born', 'year' => 1987], 'candidates' => 2]], 'first.match rule "born" is not a rule of FirstClueCounter'],
    'a rule of another kind' => [fn (array $i) => [...$i, 'first' => ['match' => ['rule' => 'opened', 'year' => 1900], 'candidates' => 2]], 'first.match rule "opened" does not count a player'],
    'a list in a match' => [fn (array $i) => [...$i, 'first' => ['match' => ['rule' => 'shirt', 'team' => ['Q5']], 'candidates' => 2]], 'first.match holds only QIDs, texts and whole numbers'],
    'a fraction in a match' => [fn (array $i) => [...$i, 'first' => ['match' => ['rule' => 'shirt', 'number' => 1.5], 'candidates' => 2]], 'first.match holds only QIDs, texts and whole numbers'],
    'no candidates' => [fn (array $i) => [...$i, 'first' => ['match' => $i['first']['match']]], 'first.candidates must be a whole number from 1 to 5'],
    'zero candidates' => [fn (array $i) => [...$i, 'first' => [...$i['first'], 'candidates' => 0]], 'first.candidates must be a whole number from 1 to 5'],
    'more candidates than the limit' => [fn (array $i) => [...$i, 'first' => [...$i['first'], 'candidates' => 6]], 'first.candidates must be a whole number from 1 to 5'],
    'a text as candidates' => [fn (array $i) => [...$i, 'first' => [...$i['first'], 'candidates' => '2']], 'first.candidates must be a whole number from 1 to 5'],
    'a bare first step' => [fn (array $i) => array_replace_recursive($i, ['steps' => [0 => ['type' => 'born']]]), 'step 1 is of type "born", which is never a first clue'],
    'a first step of type caps' => [fn (array $i) => array_replace_recursive($i, ['steps' => [0 => ['type' => 'caps']]]), 'step 1 is of type "caps", which is never a first clue'],
    'one fact twice' => [fn (array $i) => array_replace_recursive($i, ['steps' => [1 => ['fact' => 'club:Q5'], 5 => ['fact' => 'club:Q5']]]), 'steps 2 and 6 state the same fact "club:Q5"'],
    'two steps alike after normalising' => [fn (array $i) => array_replace_recursive($i, ['steps' => [1 => ['text' => 'Born in 1980'], 4 => ['text' => 'born in 1980!'], 5 => ['text' => 'Born, in 1980']]]), 'steps 2 and 5 are the same after normalising'],
]);

it('allows equal ranks, and as many steps of a type as the limit says', function () {
    $item = sbsFileItem();
    $item['steps'][1]['rank'] = 1;
    $item['steps'][1]['type'] = $item['steps'][0]['type'];

    expect(sbsFileOf([$item])->errors())->toBe([
        'step-by-step-generated.json: "player-q900001" has 2 steps of type "type1", at most 1',
    ]);

    config(['content.step_by_step.max_per_type' => 2]);

    expect(sbsFileOf([$item])->errors())->toBe([]);
});

it('takes the most candidates of the first clue from the config', function () {
    $item = sbsFileItem(changes: ['first' => ['match' => ['rule' => 'shirt', 'number' => 10], 'candidates' => 6]]);

    expect(sbsFileOf([$item])->errors())->toBe(['step-by-step-generated.json: "player-q900001" first.candidates must be a whole number from 1 to 5']);

    config(['content.step_by_step.first_clue_max_candidates' => 6]);

    expect(sbsFileOf([$item])->errors())->toBe([]);
});

it('accepts a first clue of every kind with its rule', function (string $kind) {
    expect(sbsFileOf([sbsFileItem($kind)])->errors())->toBe([]);
})->with(['player', 'club', 'nation', 'stadium', 'competition']);

it('accepts two puzzles with the same first step', function () {
    $first = array_replace_recursive(sbsFileItem(), ['steps' => [0 => ['text' => 'Born in 1987']]]);
    $second = array_replace_recursive(sbsFileItem('player', 'Q900002', 'Fixture Player 2'), ['steps' => [0 => ['text' => 'born in 1987.']]]);

    expect(sbsFileOf([$first, $second])->errors())->toBe([]);
});

it('lists every error of the file at once', function () {
    $file = sbsFileOf([
        sbsFileItem(changes: ['difficulty' => 9, 'name' => '']),
        sbsFileItem('club', 'Q700001', 'Fixture Club', ['tags' => []]),
    ]);

    expect($file->errors())->toBe([
        'step-by-step-generated.json: "player-q900001" needs a name',
        'step-by-step-generated.json: "player-q900001" difficulty 9 is not 1, 2 or 3',
        'step-by-step-generated.json: "club-q700001" needs tags',
    ]);
});

/** Syncs the valid fixture pack, with a stadium and a competition added to its persons, nations and club. */
function sbsFilePack(): void
{
    config(['content.path' => ContentPackFixture::make(['entities' => fn (array $entities) => [
        ...$entities,
        ['qid' => 'Q600010', 'kind' => 'stadium', 'name' => 'Fixture Stadium', 'aliases' => []],
        ['qid' => 'Q600001', 'kind' => 'competition', 'type' => 'cup', 'name' => 'Fixture Cup', 'aliases' => []],
    ]])]);
    test()->seed(ContentPackSeeder::class);
}

it('finds every answer, name and tag of a file in the database, for every kind', function () {
    sbsFilePack();
    $file = sbsFileOf([
        sbsFileItem(changes: ['tags' => ['Q600001', 'Q600010', 'Q700001', 'Q800001', 'Q900001']]),
        sbsFileItem('club', 'Q700001', 'Fixture Club'),
        sbsFileItem('nation', 'Q800001', 'Fixture Nation 1'),
        sbsFileItem('stadium', 'Q600010', 'Fixture Stadium'),
        sbsFileItem('competition', 'Q600001', 'Fixture Cup'),
    ]);

    expect($file->errors())->toBe([])
        ->and($file->checkDatabase())->toBe([]);
});

it('reports what a file names that is not in the database as it says', function () {
    sbsFilePack();
    $file = sbsFileOf([
        sbsFileItem('player', 'Q999999', 'Nobody'),
        sbsFileItem('club', 'Q800001', 'Fixture Nation 1'),
        sbsFileItem(changes: ['name' => 'Someone Else']),
        sbsFileItem('player', 'Q900002', 'Fixture Player 2', ['tags' => ['Q900002', 'Q123456']]),
    ]);

    expect($file->errors())->toBe([])
        ->and($file->checkDatabase())->toBe([
            'step-by-step-generated.json: "player-q999999" answer "Q999999" is not in the catalogue',
            'step-by-step-generated.json: "player-q999999" tag "Q999999" is not in the catalogue',
            'step-by-step-generated.json: "club-q800001" answer "Q800001" is a nation, not a club',
            'step-by-step-generated.json: "player-q900001" name "Someone Else" is not the stored name "Fixture Player 1" of Q900001',
            'step-by-step-generated.json: "player-q900002" tag "Q123456" is not in the catalogue',
        ]);
});

it('names the expected kind of every answer kind', function (string $kind, string $expected) {
    sbsFilePack();

    expect(sbsFileOf([sbsFileItem($kind, 'Q900001')])->checkDatabase())->toBe($kind === 'player' ? [] : [
        "step-by-step-generated.json: \"$kind-q900001\" answer \"Q900001\" is a person, not a $expected",
    ]);
})->with([['player', 'person'], ['club', 'club'], ['nation', 'nation'], ['stadium', 'stadium'], ['competition', 'competition']]);

it('encodes items as one JSON list, indented by one space per level, with a trailing newline', function () {
    $items = [['key' => 'player-q1', 'name' => 'Pelé "O Rei"', 'extra_aliases' => [], 'tags' => ['Q1'], 'first' => ['match' => ['rule' => 'shirt', 'number' => 10], 'candidates' => 2], 'steps' => [['type' => 'shirt', 'rank' => 1, 'fact' => 'edition:Q5', 'keys' => ['edition:Q5'], 'text' => 'AC/DC']]]];

    expect(StepByStepFile::encode($items))->toBe(<<<'JSON'
        [
         {
          "key": "player-q1",
          "name": "Pelé \"O Rei\"",
          "extra_aliases": [],
          "tags": [
           "Q1"
          ],
          "first": {
           "match": {
            "rule": "shirt",
            "number": 10
           },
           "candidates": 2
          },
          "steps": [
           {
            "type": "shirt",
            "rank": 1,
            "fact": "edition:Q5",
            "keys": [
             "edition:Q5"
            ],
            "text": "AC/DC"
           }
          ]
         }
        ]

        JSON)
        ->and(StepByStepFile::encode([]))->toBe("[]\n");
});

it('reads back what it encodes', function () {
    $items = [sbsFileItem(), sbsFileItem('club', 'Q700001', 'Fixture Club')];
    $file = StepByStepFile::load(sbsFileDir(StepByStepFile::encode($items)));

    expect($file->errors())->toBe([])
        ->and($file->items())->toBe($items);
});
