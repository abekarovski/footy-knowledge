<?php

use App\Content\Generation\Difficulty;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

// The difficulty of a generated Connections puzzle: the 4th lowest of its pair scores (Wikidata sitelink counts)
// against four tiers, 1 (everybody knows them) to 5.

const DIFFICULTY_TIERS = [100, 70, 50, 35];

it('puts the 4th lowest pair score into the tiers', function (array $scores, int $difficulty) {
    expect(Difficulty::of($scores, DIFFICULTY_TIERS))->toBe($difficulty);
})->with([
    'all at the first tier' => [array_fill(0, 8, 100), 1],
    'just under it' => [array_fill(0, 8, 99), 2],
    'at the second tier' => [array_fill(0, 8, 70), 2],
    'just under the second' => [array_fill(0, 8, 69), 3],
    'at the third tier' => [array_fill(0, 8, 50), 3],
    'just under the third' => [array_fill(0, 8, 49), 4],
    'at the fourth tier' => [array_fill(0, 8, 35), 4],
    'just under the fourth' => [array_fill(0, 8, 34), 5],
    'no sitelinks' => [array_fill(0, 8, 0), 5],
    'three obscure pairs do not count' => [[200, 1, 200, 2, 200, 3, 200, 200], 1],
    'the fourth obscure pair does' => [[200, 1, 200, 2, 200, 3, 70, 4], 5],
    'unsorted' => [[200, 200, 1, 2, 3, 200, 70, 200], 2],
]);

it('never gives pairs with higher scores a higher difficulty than pairs with lower ones', function () {
    $random = new Randomizer(new Xoshiro256StarStar(hash('sha256', 'difficulty', true)));
    $values = [0, 1, 20, 34, 35, 36, 49, 50, 69, 70, 99, 100, 250];

    for ($run = 0; $run < 500; $run++) {
        $lower = array_map(fn () => $values[$random->getInt(0, count($values) - 1)], range(1, 8));
        foreach ([1, 15, 40, 100] as $raise) {
            // Raise every score, then a single one.
            $higher = array_map(fn (int $score) => $score + $raise, $lower);
            $one = $lower;
            $one[$random->getInt(0, 7)] += $raise;

            expect(Difficulty::of($higher, DIFFICULTY_TIERS))->toBeLessThanOrEqual(Difficulty::of($lower, DIFFICULTY_TIERS))
                ->and(Difficulty::of($one, DIFFICULTY_TIERS))->toBeLessThanOrEqual(Difficulty::of($lower, DIFFICULTY_TIERS));
        }
    }
});
