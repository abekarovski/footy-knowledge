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
    // family: winner 0, participant 1, shootout 1, result 2, scorer 2
    'winner term' => ['winner', QD_WORLD_CUP, 2022, null, 0, 1],
    'participant term' => ['participant', QD_WORLD_CUP, 2022, null, 1, 1],
    'shootout term' => ['shootout', QD_WORLD_CUP, 2022, null, 1, 1],
    'result term' => ['result', QD_WORLD_CUP, 2022, null, 2, 2],
    'scorer term' => ['scorer', QD_WORLD_CUP, 2022, null, 2, 2],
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
    'sitelinks 100' => ['result', QD_WORLD_CUP, 2022, 100, 1, 1],
    'sitelinks 99' => ['result', QD_WORLD_CUP, 2022, 99, 2, 2],
    'sitelinks 40' => ['result', QD_WORLD_CUP, 2022, 40, 2, 2],
    'sitelinks 39' => ['result', QD_WORLD_CUP, 2022, 39, 3, 2],
    'sitelinks 0' => ['result', QD_WORLD_CUP, 2022, 0, 3, 2],
    'no sitelinks row' => ['result', QD_WORLD_CUP, 2022, null, 2, 2],
    // sums
    'easiest' => ['winner', QD_WORLD_CUP, 2022, 300, -1, 1],
    'score 3 is medium' => ['winner', QD_LA_LIGA, 1995, null, 3, 2],
    'score 4 is hard' => ['participant', QD_WORLD_CUP, 1990, 39, 4, 3],
    'hardest' => ['scorer', QD_EURO, 1960, 0, 6, 3],
    'old rare result' => ['result', QD_EURO, 1995, 39, 6, 3],
    'recent famous shootout' => ['shootout', QD_EURO, 2021, 100, 1, 1],
    'older scorer' => ['scorer', QD_WORLD_CUP, 2014, null, 3, 2],
]);

it('maps scores to levels', function (int $score, int $level) {
    expect(QuickfireDifficulty::level($score))->toBe($level);
})->with([[-1, 1], [0, 1], [1, 1], [2, 2], [3, 2], [4, 3], [6, 3]]);

it('refuses an unknown family', function () {
    QuickfireDifficulty::score('career', QD_WORLD_CUP, 2022, null);
})->throws(InvalidArgumentException::class);
