<?php

use Illuminate\Support\Facades\Artisan;
use Tests\Fixtures\ContentPackFixture;

// The pack rules of the Associations files, through content:sync --dry-run: difficulty and tags on every item, and
// the generated file associations-generated.json.

afterEach(fn () => ContentPackFixture::cleanup());

/**
 * A generated item the pack accepts: no QID of it is in the fixture entities.json, every column has one catalogue
 * source (a Wikidata statement or a file of a GitHub dataset).
 *
 * @return array<string, mixed>
 */
function associationsPackGenerated(): array
{
    $columns = [];
    foreach (['Q615', 'Q1835', 'Q17499', 'Q20110'] as $i => $qid) {
        $columns[] = [
            'answer' => $qid,
            'name' => "Generated Player $i",
            'clues' => ["Generated $i one", "Generated $i two", "Generated $i three", "Generated $i four"],
            'extra_aliases' => ["Generated $i"],
            'sources' => [$i % 2 === 0
                ? ['url' => "https://www.wikidata.org/wiki/$qid#$qid\$fixture", 'note' => 'catalogue spells']
                : ['url' => 'https://github.com/openfootball/euro/blob/0000000000000000000000000000000000000000/euro.txt#L1', 'note' => 'catalogue squads']],
        ];
    }

    return [
        'key' => 'club-q7156-q615-q1835-q17499-q20110',
        'difficulty' => 1,
        'tags' => ['Q615', 'Q1835', 'Q7156', 'Q17499', 'Q20110'],
        'columns' => $columns,
        'final' => ['text' => 'Generated Club', 'accept' => [], 'keyword_groups' => [[' generated club ']]],
        'facts_as_of' => '2020-01-01',
    ];
}

/**
 * A copy of the valid fixture pack with $changes applied and, when $generated is not null, those items as
 * associations-generated.json.
 *
 * @param  array<string, (callable(mixed): mixed)|null>  $changes
 * @param  list<array<string, mixed>>|null  $generated
 */
function associationsPackDir(array $changes = [], ?array $generated = null): string
{
    return ContentPackFixture::make($changes, $generated === null ? [] : [
        'associations-generated.json' => json_encode($generated, JSON_THROW_ON_ERROR),
    ]);
}

/**
 * content:sync --dry-run of a pack directory: the exit code and the indented lines (the errors of a refused pack).
 *
 * @return array{int, list<string>}
 */
function associationsPackDryRun(?string $dir): array
{
    $exit = Artisan::call('content:sync', ['--dry-run' => true, ...($dir === null ? [] : ['--path' => $dir])]);
    $lines = array_values(array_filter(explode("\n", Artisan::output()), fn (string $line) => str_starts_with($line, '  ')));

    return [$exit, array_map(fn (string $line) => mb_substr($line, 2), $lines)];
}

/** A change of the first item of associations.json. */
function associationsPackFirst(Closure $change): array
{
    return ['associations' => function (array $items) use ($change) {
        $items[0] = $change($items[0]);

        return $items;
    }];
}

it('refuses an Associations item with a missing or wrong difficulty, tags, column or clue count', function (Closure $change, string $error) {
    expect(associationsPackDryRun(associationsPackDir(associationsPackFirst($change))))
        ->toBe([1, ["associations.json: $error"]]);
})->with([
    'no difficulty' => [function (array $item) {
        unset($item['difficulty']);

        return $item;
    }, '"fixture-association" needs a difficulty (1 easy, 2 medium, 3 hard)'],
    'difficulty 0' => [fn (array $item) => [...$item, 'difficulty' => 0], '"fixture-association" difficulty must be 1, 2 or 3, got 0'],
    'difficulty 4' => [fn (array $item) => [...$item, 'difficulty' => 4], '"fixture-association" difficulty must be 1, 2 or 3, got 4'],
    'difficulty "2"' => [fn (array $item) => [...$item, 'difficulty' => '2'], '"fixture-association" difficulty must be 1, 2 or 3, got "2"'],
    'no tags' => [function (array $item) {
        unset($item['tags']);

        return $item;
    }, '"fixture-association" needs tags: a non-empty list of QIDs'],
    'empty tags' => [fn (array $item) => [...$item, 'tags' => []], '"fixture-association" needs tags: a non-empty list of QIDs'],
    'tags that are no list' => [fn (array $item) => [...$item, 'tags' => ['a' => 'Q900001']], '"fixture-association" needs tags: a non-empty list of QIDs'],
    'unknown tag' => [fn (array $item) => [...$item, 'tags' => ['Q900001', 'Q123456789']], '"fixture-association" uses unknown qid "Q123456789"'],
    'tag that is no text' => [fn (array $item) => [...$item, 'tags' => [7]], '"fixture-association" tag 1 needs a qid'],
    'tag twice' => [fn (array $item) => [...$item, 'tags' => ['Q900001', 'Q900002', 'Q900001']], '"fixture-association" has the tag "Q900001" twice'],
    '3 columns' => [fn (array $item) => [...$item, 'columns' => array_slice($item['columns'], 0, 3)], '"fixture-association" needs exactly 4 columns'],
    '5 clues' => [function (array $item) {
        $item['columns'][0]['clues'][] = 'A clue 5';

        return $item;
    }, '"fixture-association" column A needs exactly 4 clues'],
]);

it('passes a generated item with one catalogue source per column and QIDs outside entities.json', function () {
    [$exit, $lines] = associationsPackDryRun(associationsPackDir([], [associationsPackGenerated()]));

    // Nothing stores the item's QIDs, so the dry run would skip it; the pack itself has no error.
    expect($exit)->toBe(0)
        ->and($lines)->toContain('associations: 1 created')
        ->and($lines)->toContain('associations-generated: 1 skipped');
});

it('does not hold a generated item to content.primary_domains', function () {
    // Every hand-written fixture item has an example.org source; the generated ones cite only Wikidata and GitHub.
    config(['content.primary_domains' => ['example.org']]);

    [$exit, $lines] = associationsPackDryRun(associationsPackDir([], [associationsPackGenerated()]));

    expect($exit)->toBe(0, implode("\n", $lines))
        ->and($lines)->toContain('associations-generated: 1 skipped');
});

it('refuses a generated item that breaks a rule of the generated file', function (Closure $change, string $error) {
    expect(associationsPackDryRun(associationsPackDir([], [$change(associationsPackGenerated())])))
        ->toBe([1, ["associations-generated.json: $error"]]);
})->with([
    'a column without sources' => [function (array $item) {
        $item['columns'][1]['sources'] = [];

        return $item;
    }, '"club-q7156-q615-q1835-q17499-q20110" column B needs at least 1 source, has 0'],
    'a key of associations.json' => [fn (array $item) => [...$item, 'key' => 'fixture-association'], '"fixture-association" is also a key in associations.json'],
    'a context' => [fn (array $item) => [...$item, 'context' => 'Q700001'], '"club-q7156-q615-q1835-q17499-q20110": a generated item has no context'],
    'a clue A1 of associations.json' => [function (array $item) {
        $item['columns'][0]['clues'][0] = 'a CLUE 1!';

        return $item;
    }, '"club-q7156-q615-q1835-q17499-q20110" clue A1 "a CLUE 1!" is also clue A1 of associations.json "fixture-association"'],
    'no difficulty' => [function (array $item) {
        unset($item['difficulty']);

        return $item;
    }, '"club-q7156-q615-q1835-q17499-q20110" needs a difficulty (1 easy, 2 medium, 3 hard)'],
    'no tags' => [fn (array $item) => [...$item, 'tags' => []], '"club-q7156-q615-q1835-q17499-q20110" needs tags: a non-empty list of QIDs'],
    'a tag that is no QID' => [fn (array $item) => [...$item, 'tags' => ['Q615', 'Messi']], '"club-q7156-q615-q1835-q17499-q20110" tag "Messi" is not a QID'],
    'a tag twice' => [fn (array $item) => [...$item, 'tags' => ['Q615', 'Q615']], '"club-q7156-q615-q1835-q17499-q20110" has the tag "Q615" twice'],
    'an answer that is no QID' => [function (array $item) {
        $item['columns'][2]['answer'] = 'Q0';

        return $item;
    }, '"club-q7156-q615-q1835-q17499-q20110" column C answer "Q0" is not a QID'],
    'a column without a name' => [function (array $item) {
        unset($item['columns'][3]['name']);

        return $item;
    }, '"club-q7156-q615-q1835-q17499-q20110" column D needs a name of at most 150 characters'],
    'a name of 151 characters' => [function (array $item) {
        $item['columns'][3]['name'] = str_repeat('a', 151);

        return $item;
    }, '"club-q7156-q615-q1835-q17499-q20110" column D needs a name of at most 150 characters'],
    '3 columns' => [fn (array $item) => [...$item, 'columns' => array_slice($item['columns'], 0, 3)], '"club-q7156-q615-q1835-q17499-q20110" needs exactly 4 columns'],
    '3 clues' => [function (array $item) {
        array_pop($item['columns'][0]['clues']);

        return $item;
    }, '"club-q7156-q615-q1835-q17499-q20110" column A needs exactly 4 clues'],
]);

it('refuses a clue A1 two items of one file start with', function (bool $generated, string $error) {
    $second = function (array $items): array {
        $copy = $items[0];
        $copy['key'] = 'second-item';

        return [...$items, $copy];
    };
    $dir = $generated
        ? associationsPackDir([], $second([associationsPackGenerated()]))
        : associationsPackDir(['associations' => $second]);

    expect(associationsPackDryRun($dir))->toBe([1, [$error]]);
})->with([
    'associations.json' => [false, 'associations.json: "second-item" clue A1 "A clue 1" is also clue A1 of associations.json "fixture-association"'],
    'associations-generated.json' => [true, 'associations-generated.json: "second-item" clue A1 "Generated 0 one" is also clue A1 of associations-generated.json "club-q7156-q615-q1835-q17499-q20110"'],
]);

it('refuses a generated file that is not one JSON array', function () {
    [$exit, $lines] = associationsPackDryRun(ContentPackFixture::make([], ['associations-generated.json' => '{"key": "x"}']));

    expect($exit)->toBe(1)
        ->and($lines)->toBe(['associations-generated.json: must be one top-level array']);
});

it('passes content:sync --dry-run on the committed pack', function () {
    [$exit, $lines] = associationsPackDryRun(null);

    expect($exit)->toBe(0, implode("\n", $lines));
});
