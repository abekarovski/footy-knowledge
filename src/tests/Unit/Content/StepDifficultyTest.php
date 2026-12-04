<?php

use App\Content\Generation\StepDifficulty;

it('keeps an answer whose sitelink count reaches the threshold', function (?int $sitelinks, bool $eligible) {
    expect(StepDifficulty::eligible($sitelinks, 30))->toBe($eligible);
})->with([
    'unknown count' => [null, false],
    'one below' => [29, false],
    'at the threshold' => [30, true],
    'above' => [31, true],
]);

it('gives the level as one plus the number of tiers the count is below', function (?int $sitelinks, int $level) {
    expect(StepDifficulty::level($sitelinks, [100, 70]))->toBe($level);
})->with([
    'at the first tier' => [100, 1],
    'above the first tier' => [250, 1],
    'below the first tier' => [99, 2],
    'at the second tier' => [70, 2],
    'below the second tier' => [69, 3],
    'unknown count' => [null, 3],
]);
