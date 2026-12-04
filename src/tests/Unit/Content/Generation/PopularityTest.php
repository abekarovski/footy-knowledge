<?php

use App\Content\Generation\Associations\Popularity;

it('rates the lowest sitelink count against the bands', function (int $lowest, int $difficulty) {
    expect(Popularity::difficulty($lowest, [60, 40]))->toBe($difficulty);
})->with([
    [250, 1],
    [60, 1],
    [59, 2],
    [40, 2],
    [39, 3],
    [30, 3],
    [0, 3],
]);

it('takes the bands it is given', function () {
    expect(Popularity::difficulty(60, [100, 80]))->toBe(3)
        ->and(Popularity::difficulty(80, [100, 80]))->toBe(2)
        ->and(Popularity::difficulty(100, [100, 80]))->toBe(1);
});
