<?php

use App\Game\PlayerStats;

it('starts below zero with one bucket and ends with the maximum alone', function () {
    $buckets = PlayerStats::buckets(-50, 190);

    expect($buckets)->toHaveCount(21)
        ->and($buckets[0])->toBe(['from' => -50, 'to' => -1])
        ->and($buckets[1])->toBe(['from' => 0, 'to' => 9])
        ->and($buckets[19])->toBe(['from' => 180, 'to' => 189])
        ->and($buckets[20])->toBe(['from' => 190, 'to' => 190]);
});

it('cuts the last bucket at the maximum', function () {
    $buckets = PlayerStats::buckets(-50, 194);

    expect($buckets)->toHaveCount(21)->and($buckets[20])->toBe(['from' => 190, 'to' => 194]);
});

it('has no bucket below zero when the minimum is not negative', function () {
    $buckets = PlayerStats::buckets(0, 190);

    expect($buckets)->toHaveCount(20)->and($buckets[0])->toBe(['from' => 0, 'to' => 9]);
});

it('puts a total in the bucket that holds it, and one outside the range in the first or last', function (int $total, int $index) {
    expect(PlayerStats::bucketOf($total, PlayerStats::buckets(-50, 190)))->toBe($index);
})->with([
    [-50, 0],
    [-1, 0],
    [0, 1],
    [9, 1],
    [10, 2],
    [189, 19],
    [190, 20],
    [194, 20],
    [-60, 0],
]);
