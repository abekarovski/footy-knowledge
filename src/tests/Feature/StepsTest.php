<?php

use App\Game\RoundType;
use App\Models\StepPuzzle;

beforeEach(function () {
    seedContent();
    $this->game = startGame();
    $this->id = $this->game['id'];
    $this->puzzle = StepPuzzle::find(roundOf($this->id, RoundType::Steps)->content['puzzle_id']);
});

function st(array $game): array
{
    return $game['rounds']['steps'];
}

it('opens one clue per step, worth 20 down to 8', function () {
    $view = st($this->game)['view'];
    expect($view['step'])->toBe(1)->and($view['worth'])->toBe(20)->and($view['clues'])->toBe([$this->puzzle->clues[0]]);

    $view = st(play($this->id, 'steps/next')->assertOk()->json())['view'];
    expect($view['step'])->toBe(2)->and($view['worth'])->toBe(18)->and($view['clues'])->toHaveCount(2);
});

it('scores a right guess by its step and reveals the answer', function () {
    play($this->id, 'steps/next');
    $round = st(play($this->id, 'steps/guess', ['guess' => mb_strtoupper($this->puzzle->aliases[0])])->assertOk()->json());

    expect($round['score'])->toBe(18)->and($round['completed'])->toBeTrue()
        ->and($round['view']['win'])->toBeTrue()
        ->and($round['view']['answer'])->toBe($this->puzzle->answer)
        ->and($round['view']['clues'])->toBe($this->puzzle->clues);
});

it('forgives a typo', function () {
    $alias = $this->puzzle->aliases[0];
    $typo = mb_substr($alias, 0, -1);
    expect(st(play($this->id, 'steps/guess', ['guess' => $typo])->json())['score'])->toBe(mb_strlen($alias) >= 5 ? 20 : 0);
});

it('allows one guess per step and lists wrong guesses', function () {
    $round = st(play($this->id, 'steps/guess', ['guess' => '  Somebody Else  '])->assertOk()->json());
    expect($round['view']['tried'])->toBe(['Somebody Else'])->and($round['view']['guessed_this_step'])->toBeTrue();

    play($this->id, 'steps/guess', ['guess' => $this->puzzle->aliases[0]])->assertConflict();
    expect(st(play($this->id, 'steps/next')->json())['view']['guessed_this_step'])->toBeFalse();
});

it('ends with 0 after a wrong guess on step 7', function () {
    setState($this->id, RoundType::Steps, ['step' => 7]);
    play($this->id, 'steps/next')->assertConflict();
    $round = st(play($this->id, 'steps/guess', ['guess' => 'nobody'])->assertOk()->json());

    expect($round['completed'])->toBeTrue()->and($round['score'])->toBe(0)->and($round['view']['answer'])->toBe($this->puzzle->answer);
});

it('allows giving up only on step 7', function () {
    play($this->id, 'steps/give-up')->assertConflict();
    setState($this->id, RoundType::Steps, ['step' => 7]);

    $round = st(play($this->id, 'steps/give-up')->assertOk()->json());
    expect($round['completed'])->toBeTrue()->and($round['score'])->toBe(0)->and($round['view']['win'])->toBeFalse();
    play($this->id, 'steps/guess', ['guess' => $this->puzzle->aliases[0]])->assertConflict();
});

it('refuses an empty guess', function () {
    play($this->id, 'steps/guess', ['guess' => '   '])->assertUnprocessable();
    play($this->id, 'steps/guess', ['guess' => '!!!'])->assertUnprocessable();
});
