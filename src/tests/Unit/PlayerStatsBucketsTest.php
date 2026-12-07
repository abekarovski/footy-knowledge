<?php

use App\Game\PlayerStats;

it('starts below zero with one bucket and ends with the maximum alone', function () {
    $buckets = PlayerStats::buckets(-10, 120);

    expect($buckets)->toHaveCount(14)
        ->and($buckets[0])->toBe(['from' => -10, 'to' => -1])
        ->and($buckets[1])->toBe(['from' => 0, 'to' => 9])
        ->and($buckets[12])->toBe(['from' => 110, 'to' => 119])
        ->and($buckets[13])->toBe(['from' => 120, 'to' => 120]);
});

it('cuts the last bucket at the maximum', function () {
    $buckets = PlayerStats::buckets(-10, 124);

    expect($buckets)->toHaveCount(14)->and($buckets[13])->toBe(['from' => 120, 'to' => 124]);
});

it('has no bucket below zero when the minimum is not negative', function () {
    $buckets = PlayerStats::buckets(0, 120);

    expect($buckets)->toHaveCount(13)->and($buckets[0])->toBe(['from' => 0, 'to' => 9]);
});

it('puts a total in the bucket that holds it, and one outside the range in the first or last', function (int $total, int $index) {
    expect(PlayerStats::bucketOf($total, PlayerStats::buckets(-10, 120)))->toBe($index);
})->with([
    [-11, 0],
    [-10, 0],
    [-1, 0],
    [0, 1],
    [9, 1],
    [10, 2],
    [119, 12],
    [120, 13],
    [190, 13],
]);
