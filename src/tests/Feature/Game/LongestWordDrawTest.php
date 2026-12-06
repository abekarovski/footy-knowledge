<?php

use App\Enums\LexiconSource;
use App\Game\Rounds\LongestWordRound;
use App\Game\Support\Dictionary;
use App\Models\LexiconWord;
use Random\Engine\Mt19937;
use Random\Randomizer;

function drawWord(string $word, LexiconSource $source): void
{
    LexiconWord::query()->create([
        'word' => $word, 'display' => $word, 'length' => mb_strlen($word), 'source' => $source, 'enabled' => true,
    ]);
}

function drawRound(): LongestWordRound
{
    return new LongestWordRound(new Dictionary);
}

it('draws only boards that make at least 3 seed or term words of 4 or 5 letters', function () {
    seedContent();
    $min = config('game.longest_word.short_words_min');
    $dictionary = new Dictionary;
    $short = array_values(array_filter(
        $dictionary->seedWords(),
        fn (string $w) => mb_strlen($w) >= 4 && mb_strlen($w) <= 5,
    ));

    foreach (range(1, 60) as $n) {
        $draw = drawRound()->draw(null, new Randomizer(new Mt19937($n)));

        expect($draw['letters'])->toHaveCount(12)
            ->and(mb_strlen($draw['seed_word']))->toBeBetween(7, 10)
            ->and($dictionary->canMake($draw['seed_word'], $draw['letters']))->toBeTrue()
            ->and($draw['best_word'])->toBe($dictionary->bestWord($draw['letters']))
            ->and(drawRound()->shortWordCount($draw['letters']))->toBeGreaterThanOrEqual($min)
            ->and(count(array_filter($short, fn (string $w) => $dictionary->canMake($w, $draw['letters']))))->toBeGreaterThanOrEqual($min);
    }
});

it('draws the same board from the same seed', function () {
    seedContent();

    expect(drawRound()->draw(null, new Randomizer(new Mt19937(7))))
        ->toBe(drawRound()->draw(null, new Randomizer(new Mt19937(7))));
});

it('redraws a board below the minimum', function () {
    foreach (['WHISTLE', 'REFEREE', 'WISH', 'WILT', 'WHET'] as $word) {
        drawWord($word, LexiconSource::Seed);
    }

    foreach (range(1, 40) as $n) {
        $draw = drawRound()->draw(null, new Randomizer(new Mt19937($n)));

        expect($draw['seed_word'])->toBe('WHISTLE')
            ->and(drawRound()->shortWordCount($draw['letters']))->toBe(3);
    }
});

it('returns the fullest board it found when the lexicon cannot reach the minimum', function () {
    drawWord('REFEREE', LexiconSource::Seed);
    drawWord('FREE', LexiconSource::Seed);

    $draw = drawRound()->draw(null, new Randomizer(new Mt19937(3)));

    expect($draw['letters'])->toHaveCount(12)
        ->and($draw['seed_word'])->toBe('REFEREE')
        ->and(drawRound()->shortWordCount($draw['letters']))->toBe(1);
});

it('never counts an entity word towards the minimum and never seeds a board with one', function () {
    drawWord('WHISTLE', LexiconSource::Seed);
    foreach (['WISH', 'WILT', 'WHET', 'GOALPOSTS'] as $word) {
        drawWord($word, LexiconSource::Entity);
    }

    $draw = drawRound()->draw(null, new Randomizer(new Mt19937(5)));

    expect($draw['seed_word'])->toBe('WHISTLE')
        ->and(drawRound()->shortWordCount($draw['letters']))->toBe(0);
});
