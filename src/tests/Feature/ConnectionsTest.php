<?php

use App\Game\RoundType;

beforeEach(function () {
    seedContent();
    $this->game = startGame();
    $this->id = $this->game['id'];
    $this->tokens = array_map(null, roundOf($this->id, RoundType::Connections)->content['tokens']);
});

function cn(array $game): array
{
    return $game['rounds']['connections'];
}

it('shows ten items a side with opaque right ids', function () {
    $view = cn($this->game)['view'];

    expect($view['left'])->toHaveCount(10)
        ->and(array_column($view['left'], 'id'))->toBe(range(0, 9))
        ->and($view['right'])->toHaveCount(10)
        ->and(array_column($view['right'], 'id'))->each->not->toBeNumeric()
        ->and($view['remaining'])->toBe(10)
        ->and($view['solution'])->toBeNull();
});

it('scores a right link with 2 points and marks both sides', function () {
    $round = cn(play($this->id, 'connections/match', ['left_id' => 3, 'right_id' => $this->tokens[3]])->assertOk()->json());

    expect($round['score'])->toBe(2)
        ->and($round['view']['left'][3]['result'])->toBe('ok')
        ->and(collect($round['view']['right'])->firstWhere('id', $this->tokens[3])['linked'])->toBe(3);
});

it('gives one try per left item', function () {
    $round = cn(play($this->id, 'connections/match', ['left_id' => 0, 'right_id' => $this->tokens[1]])->assertOk()->json());
    expect($round['score'])->toBe(0)->and($round['view']['left'][0]['result'])->toBe('miss');

    play($this->id, 'connections/match', ['left_id' => 0, 'right_id' => $this->tokens[0]])->assertConflict();
    // A right item that was picked wrongly is still free.
    expect(cn(play($this->id, 'connections/match', ['left_id' => 1, 'right_id' => $this->tokens[1]])->json())['score'])->toBe(2);
    play($this->id, 'connections/match', ['left_id' => 2, 'right_id' => $this->tokens[1]])->assertConflict();
});

it('refuses unknown items', function () {
    play($this->id, 'connections/match', ['left_id' => 10, 'right_id' => $this->tokens[0]])->assertUnprocessable();
    play($this->id, 'connections/match', ['left_id' => 0, 'right_id' => 'nope'])->assertUnprocessable();
});

it('finishes with every unlinked item missed and reveals the solution', function () {
    play($this->id, 'connections/match', ['left_id' => 5, 'right_id' => $this->tokens[5]]);
    $round = cn(play($this->id, 'connections/finish')->assertOk()->json());

    expect($round['completed'])->toBeTrue()->and($round['score'])->toBe(2);
    expect(collect($round['view']['left'])->pluck('result')->countBy()->all())->toBe(['miss' => 9, 'ok' => 1])
        ->and($round['view']['solution'])->toBe($this->tokens);

    play($this->id, 'connections/finish')->assertConflict();
    play($this->id, 'connections/match', ['left_id' => 0, 'right_id' => $this->tokens[0]])->assertConflict();
});

it('ends on its own after the tenth try', function () {
    foreach (range(0, 9) as $i) {
        $game = play($this->id, 'connections/match', ['left_id' => $i, 'right_id' => $this->tokens[$i]])->assertOk()->json();
    }

    expect(cn($game)['completed'])->toBeTrue()->and(cn($game)['score'])->toBe(20)->and($game['total'])->toBe(20);
});
