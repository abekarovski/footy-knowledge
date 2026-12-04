<?php

use App\Content\Generation\Pair;
use App\Content\Generation\PairComposer;

// The composer packs pairs into puzzles: deterministically for a seed, never two clashing pairs in one.

/**
 * @param  list<string>  $uses
 * @param  list<string>  $avoids
 */
function composerPair(string $key, array $uses = [], array $avoids = []): Pair
{
    return new Pair(
        key: $key,
        left: ['text' => "left $key", 'entity_id' => null],
        right: ['text' => "right $key", 'entity_id' => null],
        uses: ["e:$key", ...$uses],
        avoids: $avoids,
        score: 50,
    );
}

/**
 * $count pairs, every $groups-th of them sharing a right text.
 *
 * @return list<Pair>
 */
function composerPairs(int $count, int $groups = 1000): array
{
    return array_map(
        fn (int $i) => composerPair(sprintf('Q%03d', $i), ['r:right '.($i % $groups)]),
        range(0, $count - 1),
    );
}

/**
 * The keys of every puzzle's pairs.
 *
 * @param  list<list<Pair>>  $puzzles
 * @return list<list<string>>
 */
function composedKeys(array $puzzles): array
{
    return array_map(fn (array $pairs) => array_map(fn (Pair $pair) => $pair->key, $pairs), $puzzles);
}

it('gives the same puzzles for the same pairs and seed, in whatever order the pairs come', function () {
    $pairs = composerPairs(40, 15);
    $composer = new PairComposer;
    $first = composedKeys($composer->compose($pairs, 'connections:club_city', 10));

    expect($first)->not->toBe([])
        ->and(composedKeys($composer->compose($pairs, 'connections:club_city', 10)))->toBe($first)
        ->and(composedKeys($composer->compose(array_reverse($pairs), 'connections:club_city', 10)))->toBe($first)
        ->and(composedKeys($composer->compose($pairs, 'connections:club_founded', 10)))->not->toBe($first);
});

it('fills every puzzle with exactly the size, sorted by key, and no two with the same pairs', function (int $size) {
    $puzzles = composedKeys((new PairComposer)->compose(composerPairs(30), 'seed', 20, $size));

    expect($puzzles)->toHaveCount(20);
    foreach ($puzzles as $keys) {
        $sorted = $keys;
        sort($sorted);
        expect($keys)->toHaveCount($size)->toBe($sorted)
            ->and(array_unique($keys))->toHaveCount($size);
    }
    expect(array_unique(array_map(fn (array $keys) => implode(',', $keys), $puzzles)))->toHaveCount(20);
})->with([8, 4]);

it('defaults to eight pairs a puzzle', function () {
    expect((new PairComposer)->compose(composerPairs(16), 'seed', 1)[0])->toHaveCount(8);
});

it('never puts two pairs that clash into one puzzle', function () {
    // 36 pairs in 12 groups of a shared use, and every second pair avoiding the entity of the pair after it.
    $pairs = array_map(function (int $i) {
        $avoids = $i % 2 === 0 ? [sprintf('e:Q%03d', $i + 1)] : [];

        return composerPair(sprintf('Q%03d', $i), ['r:right '.($i % 12)], $avoids);
    }, range(0, 35));
    $puzzles = (new PairComposer)->compose($pairs, 'seed', 30);

    expect($puzzles)->not->toBe([]);
    foreach ($puzzles as $puzzle) {
        foreach ($puzzle as $a) {
            foreach ($puzzle as $b) {
                if ($a->key !== $b->key) {
                    expect(array_intersect($a->uses, $b->uses))->toBe([])
                        ->and(array_intersect($a->avoids, $b->uses))->toBe([]);
                }
            }
        }
    }
});

it('keeps an avoided pair apart from the pair that avoids it, whichever comes first', function () {
    // Nine pairs, of which two never go together: every puzzle of eight leaves one of the two out.
    $pairs = [composerPair('Q000', [], ['e:Q008']), ...array_map(fn (int $i) => composerPair(sprintf('Q%03d', $i)), range(1, 8))];
    $puzzles = composedKeys((new PairComposer)->compose($pairs, 'seed', 10));

    expect($puzzles)->toHaveCount(2);
    foreach ($puzzles as $keys) {
        expect(in_array('Q000', $keys, true) && in_array('Q008', $keys, true))->toBeFalse();
    }
});

it('stops at the target and makes only as many puzzles as there are distinct sets', function () {
    $composer = new PairComposer;

    expect($composer->compose(composerPairs(40), 'seed', 3))->toHaveCount(3)
        ->and($composer->compose(composerPairs(8), 'seed', 5))->toHaveCount(1)
        ->and($composer->compose(composerPairs(9), 'seed', 50))->toHaveCount(9)
        ->and($composer->compose(composerPairs(7), 'seed', 5))->toBe([])
        // Forty pairs, but only seven different right texts.
        ->and($composer->compose(composerPairs(40, 7), 'seed', 5))->toBe([])
        ->and($composer->compose([], 'seed', 5))->toBe([]);
});
