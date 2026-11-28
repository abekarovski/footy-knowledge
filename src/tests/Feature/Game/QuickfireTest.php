<?php

use App\Enums\Game;
use App\Models\Guess;

beforeEach(function () {
    seedContent();
    $this->game = startGame();
    $this->id = $this->game['id'];
    $this->puzzles = puzzlesOf($this->id, Game::Quickfire);
    $this->correct = array_map(fn ($p) => (int) $p->solution['answer_index'], $this->puzzles);
});

function qf(array $game): array
{
    return $game['rounds']['quickfire'];
}

it('asks 10 different questions without the answer', function () {
    $view = qf($this->game)['view'];

    expect($view['count'])->toBe(10)->and($view['index'])->toBe(0)
        ->and($view['question'])->toBe($this->puzzles[0]->content['question'])
        ->and($view['options'])->toBe($this->puzzles[0]->content['options'])
        ->and($view)->not->toHaveKey('correct')
        ->and(collect($this->puzzles)->pluck('id')->unique())->toHaveCount(10);
});

it('scores right +10, wrong -5 and skip 0, and reveals each answer once given', function () {
    $wrong = ($this->correct[1] + 1) % 4;
    play($this->id, 'quickfire/answer', ['index' => 0, 'option' => $this->correct[0]])->assertOk();
    play($this->id, 'quickfire/answer', ['index' => 1, 'option' => $wrong])->assertOk();
    $round = qf(play($this->id, 'quickfire/answer', ['index' => 2, 'option' => null])->assertOk()->json());

    expect($round['score'])->toBe(5)
        ->and($round['view']['index'])->toBe(3)
        ->and($round['view']['right'])->toBe(1)
        ->and(array_column($round['view']['answers'], 'chosen'))->toBe([$this->correct[0], $wrong, null])
        ->and(array_column($round['view']['answers'], 'correct'))->toBe(array_slice($this->correct, 0, 3))
        ->and(array_column($round['view']['answers'], 'question'))->toBe(array_map(fn ($p) => $p->content['question'], array_slice($this->puzzles, 0, 3)));

    $guesses = Guess::query()->orderBy('id')->get();
    expect($guesses->pluck('target')->all())->toBe(['q:1', 'q:2', 'q:3'])
        ->and($guesses->pluck('accepted')->all())->toBe([true, false, false])
        ->and($guesses->pluck('points')->all())->toBe([10, -5, 0])
        ->and($guesses[0]->input)->toBe($this->puzzles[0]->content['options'][$this->correct[0]])
        ->and($guesses[2]->input)->toBe('');
});

it('accepts an answer only for the current question', function () {
    play($this->id, 'quickfire/answer', ['index' => 1, 'option' => 0])->assertConflict();
    play($this->id, 'quickfire/answer', ['index' => 0, 'option' => 0])->assertOk();
    play($this->id, 'quickfire/answer', ['index' => 0, 'option' => 1])->assertConflict();
    play($this->id, 'quickfire/answer', ['index' => 1, 'option' => 4])->assertUnprocessable();
    play($this->id, 'quickfire/answer', ['index' => 1])->assertUnprocessable()->assertJsonValidationErrors('option');
});

it('completes after the tenth question with 100 for a perfect run', function () {
    foreach ($this->correct as $i => $option) {
        $game = play($this->id, 'quickfire/answer', ['index' => $i, 'option' => $option])->json();
    }

    expect(qf($game)['completed'])->toBeTrue()->and(qf($game)['score'])->toBe(100)
        ->and(qf($game)['view']['question'])->toBeNull()->and(qf($game)['view']['done'])->toBeTrue();
    play($this->id, 'quickfire/answer', ['index' => 10, 'option' => 0])->assertConflict();
});
