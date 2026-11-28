<?php

use App\Enums\Game;
use App\Models\Guess;

beforeEach(function () {
    seedContent();
    $this->game = startGame();
    $this->id = $this->game['id'];
    $this->puzzle = puzzleOf($this->id, Game::StepByStep);
    $this->clues = $this->puzzle->content['steps'];
    $this->answer = $this->puzzle->solution['answer']['text'];
    $this->aliases = aliasesOf($this->puzzle->solution['answer']['entity_id']);
});

function st(array $game): array
{
    return $game['rounds']['steps'];
}

it('opens one clue per step, worth 20 down to 8', function () {
    $view = st($this->game)['view'];
    expect($view['step'])->toBe(1)->and($view['steps'])->toBe(7)->and($view['worth'])->toBe(20)
        ->and($view['step_points'])->toBe([20, 18, 16, 14, 12, 10, 8])
        ->and($view['clues'])->toBe([$this->clues[0]]);

    $view = st(play($this->id, 'steps/next')->assertOk()->json())['view'];
    expect($view['step'])->toBe(2)->and($view['worth'])->toBe(18)->and($view['clues'])->toBe(array_slice($this->clues, 0, 2));
});

it('scores a right guess by its step and reveals the answer', function () {
    play($this->id, 'steps/next');
    $round = st(play($this->id, 'steps/guess', ['guess' => mb_strtoupper($this->answer)])->assertOk()->json());

    expect($round['score'])->toBe(18)->and($round['completed'])->toBeTrue()
        ->and($round['view']['win'])->toBeTrue()
        ->and($round['view']['answer'])->toBe($this->answer)
        ->and($round['view']['clues'])->toBe($this->clues);

    $guess = Guess::query()->sole();
    expect($guess->target)->toBe('step:2')->and($guess->accepted)->toBeTrue()->and($guess->points)->toBe(18)
        ->and($guess->input_norm)->toBe(App\Support\TextNormalizer::norm($this->answer));
});

it('accepts every alias of the answer entity', function () {
    // Every new game must draw this puzzle.
    App\Models\Puzzle::query()->where('game', Game::StepByStep)->whereKeyNot($this->puzzle->id)
        ->update(['status' => App\Enums\PuzzleStatus::Retired]);
    expect($this->aliases)->not->toBeEmpty();
    foreach ($this->aliases as $alias) {
        $game = startGame();
        expect(st(play($game['id'], 'steps/guess', ['guess' => $alias])->json())['score'])->toBe(20);
    }
});

it('accepts the puzzle\'s extra aliases', function () {
    $solution = $this->puzzle->solution;
    $solution['extra_aliases'] = ['The Bald Genius'];
    // The round already uses the puzzle, so the edit is a new puzzle; this test writes the row directly.
    App\Models\Puzzle::query()->whereKey($this->puzzle->id)->update(['solution' => json_encode($solution)]);

    expect(st(play($this->id, 'steps/guess', ['guess' => 'the bald genius'])->json())['score'])->toBe(20);
});

it('forgives a typo', function () {
    $alias = collect($this->aliases)->sortByDesc(fn ($a) => mb_strlen($a))->first();
    $typo = mb_substr($alias, 0, -1);
    expect(st(play($this->id, 'steps/guess', ['guess' => $typo])->json())['score'])->toBe(20);
});

it('allows one guess per step and lists wrong guesses', function () {
    $round = st(play($this->id, 'steps/guess', ['guess' => '  Somebody Else  '])->assertOk()->json());
    expect($round['view']['tried'])->toBe(['Somebody Else'])->and($round['view']['guessed_this_step'])->toBeTrue();
    expect(Guess::query()->sole())->target->toBe('step:1')->accepted->toBeFalse()->points->toBe(0);

    play($this->id, 'steps/guess', ['guess' => $this->answer])->assertConflict();
    expect(st(play($this->id, 'steps/next')->json())['view']['guessed_this_step'])->toBeFalse();
});

it('ends with 0 after a wrong guess on step 7', function () {
    setState($this->id, Game::StepByStep, ['step' => 7]);
    play($this->id, 'steps/next')->assertConflict();
    $round = st(play($this->id, 'steps/guess', ['guess' => 'nobody'])->assertOk()->json());

    expect($round['completed'])->toBeTrue()->and($round['score'])->toBe(0)->and($round['view']['answer'])->toBe($this->answer);
});

it('allows giving up only on step 7', function () {
    play($this->id, 'steps/give-up')->assertConflict();
    setState($this->id, Game::StepByStep, ['step' => 7]);

    $round = st(play($this->id, 'steps/give-up')->assertOk()->json());
    expect($round['completed'])->toBeTrue()->and($round['score'])->toBe(0)->and($round['view']['win'])->toBeFalse();
    play($this->id, 'steps/guess', ['guess' => $this->answer])->assertConflict();
});

it('refuses an empty guess', function () {
    play($this->id, 'steps/guess', ['guess' => '   '])->assertUnprocessable();
    play($this->id, 'steps/guess', ['guess' => '!!!'])->assertUnprocessable()->assertJsonPath('message', 'Type a guess.');
    expect(Guess::query()->count())->toBe(0);
});
