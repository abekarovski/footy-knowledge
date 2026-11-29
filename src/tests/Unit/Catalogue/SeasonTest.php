<?php

use App\Catalogue\Season;

it('gives the first and last year of a season', function (string $season, array $years) {
    expect(Season::years($season))->toBe($years);
})->with([
    'a calendar year' => ['2022', [2022, 2022]],
    'a split season' => ['2022-23', [2022, 2023]],
    'a split season across a century' => ['1999-00', [1999, 2000]],
]);

it('refuses a season it cannot read', function (string $season) {
    expect(fn () => Season::years($season))->toThrow(InvalidArgumentException::class);
})->with(['22-23', '2022-2023', '2022-24', '', '2022-', ' 2022']);
