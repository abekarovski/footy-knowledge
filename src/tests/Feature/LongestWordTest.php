<?php

use App\Game\Rounds\LongestWordRound;
use App\Game\RoundType;
use App\Game\Support\Dictionary;

beforeEach(function () {
    seedContent();
    $this->game = startGame();
    $this->id = $this->game['id'];
    // A known board: STRIKER (in the list), TRIBE (not in the list).
    $round = roundOf($this->id, RoundType::LongestWord);
    $round->content = ['bag' => mb_str_split('STRIKERBOAXZ')];
    $round->save();
});

function lw(array $game): array
{
    return $game['rounds']['longest_word'];
}

it('draws 12 letters around a 7 to 10 letter word', function () {
    $round = app(LongestWordRound::class);
    $dictionary = app(Dictionary::class);
    foreach (range(1, 40) as $_) {
        $bag = $round->makeBag();
        expect($bag)->toHaveCount(12)->each->toMatch('/^[A-Z]$/')
            ->and(mb_strlen($dictionary->bestWord($bag)))->toBeGreaterThanOrEqual(7);
    }
});

it('shows the board only after Stop and starts a 3 + 60 second clock', function () {
    expect(lw($this->game)['view']['phase'])->toBe('pick')->and(lw($this->game)['view']['bag'])->toBeNull();

    $view = lw(play($this->id, 'longest-word/stop')->assertOk()->json())['view'];
    expect($view['phase'])->toBe('play')
        ->and($view['bag'])->toBe(mb_str_split('STRIKERBOAXZ'))
        ->and($view['play_ends_at'] - $view['stopped_at'])->toBe(12 * 250 + 60_000)
        ->and($view['computer_word'])->toBeNull();

    play($this->id, 'longest-word/stop')->assertConflict();
});

it('scores 2 points a letter for a word in the list and shows the computer word', function () {
    play($this->id, 'longest-word/stop');
    $round = lw(play($this->id, 'longest-word/submit', ['word' => 'striker'])->assertOk()->json());

    expect($round['score'])->toBe(14)
        ->and($round['completed'])->toBeTrue()
        ->and($round['view']['word'])->toBe('STRIKER')
        ->and($round['view']['in_dictionary'])->toBeTrue()
        ->and($round['view']['computer_word'])->toBe(app(Dictionary::class)->bestWord(mb_str_split('STRIKERBOAXZ')));

    play($this->id, 'longest-word/accept', ['accept' => true])->assertConflict();
});

it('refuses letters that are not on the board and keeps the clock running', function () {
    play($this->id, 'longest-word/stop');
    play($this->id, 'longest-word/submit', ['word' => 'GOALKEEPER'])
        ->assertUnprocessable()->assertJsonPath('message', 'That word uses letters that aren’t on the board.');

    expect(roundOf($this->id, RoundType::LongestWord)->state['phase'])->toBe('play');
});

it('counts a word outside the list only when the player accepts it', function () {
    play($this->id, 'longest-word/stop');
    $round = lw(play($this->id, 'longest-word/submit', ['word' => 'TRIBE'])->json());
    expect($round['score'])->toBe(0)->and($round['view']['in_dictionary'])->toBeFalse()->and($round['view']['letters_ok'])->toBeTrue();

    expect(lw(play($this->id, 'longest-word/accept', ['accept' => true])->assertOk()->json())['score'])->toBe(10);
    expect(lw(play($this->id, 'longest-word/accept', ['accept' => false])->assertOk()->json())['score'])->toBe(0);
});

it('takes No word as zero', function () {
    play($this->id, 'longest-word/stop');
    $round = lw(play($this->id, 'longest-word/submit', ['word' => null])->assertOk()->json());

    expect($round['score'])->toBe(0)->and($round['completed'])->toBeTrue()->and($round['view']['word'])->toBe('');
    play($this->id, 'longest-word/accept', ['accept' => true])->assertConflict();
});

it('accepts a submit within the grace period', function () {
    play($this->id, 'longest-word/stop');
    $this->travel(63 + 2)->seconds();

    expect(lw(play($this->id, 'longest-word/submit', ['word' => 'STRIKER'])->assertOk()->json())['score'])->toBe(14);
});

it('ends the round with no word once the clock and grace are over', function () {
    play($this->id, 'longest-word/stop');
    $this->travel(63 + 4)->seconds();

    $round = lw($this->getJson("/api/games/{$this->id}")->assertOk()->json());
    expect($round['view']['phase'])->toBe('done')->and($round['view']['word'])->toBe('')->and($round['completed'])->toBeTrue();

    play($this->id, 'longest-word/submit', ['word' => 'STRIKER'])->assertConflict();
});

it('refuses a submit before Stop', function () {
    play($this->id, 'longest-word/submit', ['word' => 'STRIKER'])->assertConflict();
});
