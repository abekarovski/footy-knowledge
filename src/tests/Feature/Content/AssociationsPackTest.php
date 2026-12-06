<?php

use Illuminate\Support\Facades\Artisan;
use Tests\Fixtures\ContentPackFixture;

// The pack rules of associations.json, through content:sync --dry-run: difficulty and tags on every item, and clue A1.

afterEach(fn () => ContentPackFixture::cleanup());

/**
 * A copy of the valid fixture pack with $changes applied.
 *
 * @param  array<string, (callable(mixed): mixed)|null>  $changes
 */
function associationsPackDir(array $changes = []): string
{
    return ContentPackFixture::make($changes);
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
    }, '"fixture-association" needs a difficulty'],
    'difficulty 0' => [fn (array $item) => [...$item, 'difficulty' => 0], '"fixture-association" difficulty must be 1, 2 or 3'],
    'difficulty 4' => [fn (array $item) => [...$item, 'difficulty' => 4], '"fixture-association" difficulty must be 1, 2 or 3'],
    'difficulty "2"' => [fn (array $item) => [...$item, 'difficulty' => '2'], '"fixture-association" difficulty must be 1, 2 or 3'],
    'no tags' => [function (array $item) {
        unset($item['tags']);

        return $item;
    }, '"fixture-association" needs tags'],
    'empty tags' => [fn (array $item) => [...$item, 'tags' => []], '"fixture-association" needs tags'],
    'tags that are no list' => [fn (array $item) => [...$item, 'tags' => ['a' => 'Q900001']], '"fixture-association" needs tags'],
    'unknown tag' => [fn (array $item) => [...$item, 'tags' => ['Q900001', 'Q123456789']], '"fixture-association" uses unknown qid "Q123456789"'],
    'tag that is no text' => [fn (array $item) => [...$item, 'tags' => [7]], '"fixture-association" tag 7 is not a QID'],
    'tag twice' => [fn (array $item) => [...$item, 'tags' => ['Q900001', 'Q900002', 'Q900001']], '"fixture-association" has the tag "Q900001" twice'],
    '3 columns' => [fn (array $item) => [...$item, 'columns' => array_slice($item['columns'], 0, 3)], '"fixture-association" needs exactly 4 columns'],
    '5 clues' => [function (array $item) {
        $item['columns'][0]['clues'][] = 'A clue 5';

        return $item;
    }, '"fixture-association" column A needs exactly 4 clues'],
]);

it('refuses a clue A1 two items start with', function () {
    $second = function (array $items): array {
        $copy = $items[0];
        $copy['key'] = 'second-item';

        return [...$items, $copy];
    };

    expect(associationsPackDryRun(associationsPackDir(['associations' => $second])))
        ->toBe([1, ['associations.json: "second-item" clue A1 "A clue 1" is also clue A1 of associations.json "fixture-association"']]);
});

it('passes content:sync --dry-run on the committed pack', function () {
    [$exit, $lines] = associationsPackDryRun(null);

    expect($exit)->toBe(0, implode("\n", $lines));
});
