<?php

use App\Content\Generation\QuickfireDifficulty;

const QD_WORLD_CUP = 'Q19317';
const QD_PREMIER_LEAGUE = 'Q9448';
const QD_CHAMPIONS_LEAGUE = 'Q18756';
const QD_LA_LIGA = 'Q324867';
const QD_EURO = 'Q260858';

it('fixes the reference year of the age term', function () {
    expect(QuickfireDifficulty::REFERENCE_YEAR)->toBe(2026);
});

it('gives the documented score and level', function (string $family, string $competition, int $year, ?int $sitelinks, int $score, int $level) {
    expect(QuickfireDifficulty::score($family, $competition, $year, $sitelinks))->toBe($score)
        ->and(QuickfireDifficulty::level($score))->toBe($level);
})->with([
    // family: winner 0, shootout 1
    'winner term' => ['winner', QD_WORLD_CUP, 2022, null, 0, 1],
    'shootout term' => ['shootout', QD_WORLD_CUP, 2022, null, 1, 1],
    // competition: World Cup, Premier League and Champions League 0, any other +1
    'Premier League' => ['winner', QD_PREMIER_LEAGUE, 2022, null, 0, 1],
    'Champions League' => ['winner', QD_CHAMPIONS_LEAGUE, 2022, null, 0, 1],
    'La Liga' => ['winner', QD_LA_LIGA, 2022, null, 1, 1],
    'Euro' => ['winner', QD_EURO, 2022, null, 1, 1],
    // age from 2026: 0 to 8 none, 9 to 30 +1, over 30 +2
    'age 0' => ['winner', QD_WORLD_CUP, 2026, null, 0, 1],
    'age 8' => ['winner', QD_WORLD_CUP, 2018, null, 0, 1],
    'age 9' => ['winner', QD_WORLD_CUP, 2017, null, 1, 1],
    'age 30' => ['winner', QD_WORLD_CUP, 1996, null, 1, 1],
    'age 31' => ['winner', QD_WORLD_CUP, 1995, null, 2, 2],
    // sitelinks: 100 or more -1, 40 to 99 none, under 40 +1, no row none
    'sitelinks 100' => ['shootout', QD_WORLD_CUP, 2022, 100, 0, 1],
    'sitelinks 99' => ['shootout', QD_WORLD_CUP, 2022, 99, 1, 1],
    'sitelinks 40' => ['shootout', QD_WORLD_CUP, 2022, 40, 1, 1],
    'sitelinks 39' => ['shootout', QD_WORLD_CUP, 2022, 39, 2, 2],
    'sitelinks 0' => ['shootout', QD_WORLD_CUP, 2022, 0, 2, 2],
    'no sitelinks row' => ['shootout', QD_WORLD_CUP, 2022, null, 1, 1],
    // sums
    'easiest' => ['winner', QD_WORLD_CUP, 2022, 300, -1, 1],
    'score 3 is medium' => ['winner', QD_LA_LIGA, 1995, null, 3, 2],
    'score 4 is hard' => ['shootout', QD_WORLD_CUP, 1990, 39, 4, 3],
    'hardest' => ['shootout', QD_EURO, 1960, 0, 5, 3],
    'old rare shootout' => ['shootout', QD_EURO, 1995, 39, 5, 3],
    'recent famous shootout' => ['shootout', QD_EURO, 2021, 100, 1, 1],
    'older shootout' => ['shootout', QD_WORLD_CUP, 2014, null, 2, 2],
]);

it('maps scores to levels', function (int $score, int $level) {
    expect(QuickfireDifficulty::level($score))->toBe($level);
})->with([[-1, 1], [0, 1], [1, 1], [2, 2], [3, 2], [4, 3], [6, 3]]);

it('refuses an unknown family', function (string $family) {
    QuickfireDifficulty::score($family, QD_WORLD_CUP, 2022, null);
})->with(['career', 'result', 'scorer', 'participant'])->throws(InvalidArgumentException::class);
