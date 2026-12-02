<?php

use App\Catalogue\JsonLines;

function jsonLinesFile(string $content): string
{
    $path = tempnam(sys_get_temp_dir(), 'footy-jsonl-');
    file_put_contents($path, $content);

    return $path;
}

it('reads a file lazily: a generator keyed by line number, empty lines skipped', function () {
    $path = jsonLinesFile("{\"a\":1}\n\n{\"a\":2}\n");

    $lines = JsonLines::read($path);

    expect($lines)->toBeInstanceOf(Generator::class)
        ->and(iterator_to_array($lines))->toBe([1 => ['a' => 1], 3 => ['a' => 2]]);
    unlink($path);
});

it('gives the raw lines and says whether the last one ends in a newline', function () {
    $complete = jsonLinesFile("x\ny\n");
    $open = jsonLinesFile("x\ny");
    $empty = jsonLinesFile('');

    $lines = JsonLines::lines($complete);
    expect(iterator_to_array($lines))->toBe([1 => 'x', 2 => 'y'])
        ->and($lines->getReturn())->toBeTrue();

    $lines = JsonLines::lines($open);
    expect(iterator_to_array($lines))->toBe([1 => 'x', 2 => 'y'])
        ->and($lines->getReturn())->toBeFalse();

    $lines = JsonLines::lines($empty);
    expect(iterator_to_array($lines))->toBe([])
        ->and($lines->getReturn())->toBeTrue();
    array_map(unlink(...), [$complete, $open, $empty]);
});

it('reads a line again from the byte offset scan() gave, in any order', function () {
    $path = jsonLinesFile("{\"n\":\"é\"}\n{\"n\":\"two\"}\n{\"n\":\"three\"}\n");
    $offsets = array_keys(iterator_to_array(JsonLines::scan($path)));

    expect($offsets)->toBe([0, 11, 23])
        ->and(iterator_to_array(JsonLines::at($path, [23, 0]), false))->toBe([['n' => 'three'], ['n' => 'é']])
        ->and(iterator_to_array(JsonLines::at($path, []), false))->toBe([]);
    unlink($path);
});

it('cuts any iterable into lists of the size, the last one shorter', function () {
    $chunks = JsonLines::chunks((fn () => yield from [1, 2, 3, 4, 5])(), 2);

    expect($chunks)->toBeInstanceOf(Generator::class)
        ->and(iterator_to_array($chunks, false))->toBe([[1, 2], [3, 4], [5]])
        ->and(iterator_to_array(JsonLines::chunks([], 2), false))->toBe([]);
});

it('reads a line of any length whole', function () {
    $long = str_repeat('é', 50_000);
    $path = jsonLinesFile(json_encode(['n' => $long], JSON_UNESCAPED_UNICODE)."\n".json_encode(['n' => 'short'])."\n");

    expect(iterator_to_array(JsonLines::read($path), false))->toBe([['n' => $long], ['n' => 'short']]);
    $offsets = array_keys(iterator_to_array(JsonLines::scan($path)));
    expect(iterator_to_array(JsonLines::at($path, [$offsets[1]]), false))->toBe([['n' => 'short']]);
    unlink($path);
});
