<?php

use App\Game\RoundType;
use App\Models\QuizQuestion;

beforeEach(function () {
    seedContent();
    $this->game = startGame();
    $this->id = $this->game['id'];
    $ids = roundOf($this->id, RoundType::Quickfire)->content['question_ids'];
    $this->correct = array_map(fn (int $id) => QuizQuestion::find($id)->correct_option, $ids);
});

function qf(array $game): array
{
    return $game['rounds']['quickfire'];
}

it('asks 10 different questions in a random order without the answer', function () {
    $view = qf($this->game)['view'];

    expect($view['count'])->toBe(10)->and($view['index'])->toBe(0)
        ->and($view['options'])->toHaveCount(4)->and($view)->not->toHaveKey('correct')
        ->and(array_unique(roundOf($this->id, RoundType::Quickfire)->content['question_ids']))->toHaveCount(10);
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
        ->and(array_column($round['view']['answers'], 'correct'))->toBe(array_slice($this->correct, 0, 3));
});

it('accepts an answer only for the current question', function () {
    play($this->id, 'quickfire/answer', ['index' => 1, 'option' => 0])->assertConflict();
    play($this->id, 'quickfire/answer', ['index' => 0, 'option' => 0])->assertOk();
    play($this->id, 'quickfire/answer', ['index' => 0, 'option' => 1])->assertConflict();
    play($this->id, 'quickfire/answer', ['index' => 1, 'option' => 4])->assertUnprocessable();
});

it('completes after the tenth question with 100 for a perfect run', function () {
    foreach ($this->correct as $i => $option) {
        $game = play($this->id, 'quickfire/answer', ['index' => $i, 'option' => $option])->json();
    }

    expect(qf($game)['completed'])->toBeTrue()->and(qf($game)['score'])->toBe(100)
        ->and(qf($game)['view']['question'])->toBeNull()->and(qf($game)['view']['done'])->toBeTrue();
    play($this->id, 'quickfire/answer', ['index' => 10, 'option' => 0])->assertConflict();
});
