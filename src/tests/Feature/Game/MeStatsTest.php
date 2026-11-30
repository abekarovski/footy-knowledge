<?php

use App\Enums\Game;
use App\Enums\RoundSetKind;
use App\Models\Play;
use App\Models\RoundSet;
use App\Models\User;

/** Finishes a new game for the user with the given number (0 to 10) of right Quickfire answers: 10 points each. */
function finishGameWithRightAnswers(User $user, int $right): int
{
    $game = startGame($user);
    foreach (array_slice(puzzlesOf($game['id'], Game::Quickfire), 0, $right) as $i => $puzzle) {
        play($game['id'], 'quickfire/answer', ['index' => $i, 'option' => $puzzle->solution['answer_index']])->assertOk();
    }
    play($game['id'], 'finish')->assertOk();

    return $game['id'];
}

it('returns no best and no average without finished games', function () {
    seedContent();
    $this->actingAs(User::factory()->create());

    $this->getJson('/api/me/stats')->assertOk()->assertExactJson(['played' => 0, 'best' => null, 'average' => null]);
});

it('counts the finished solo games of the caller', function () {
    seedContent();
    $user = User::factory()->create();
    finishGameWithRightAnswers($user, 1);
    finishGameWithRightAnswers($user, 10);

    $stats = $this->getJson('/api/me/stats')->assertOk()->json();

    expect($stats)->toBe(['played' => 2, 'best' => 100, 'average' => 55.0])
        ->and($stats['average'])->toBeFloat();
});

it('leaves out a game in progress', function () {
    seedContent();
    $user = User::factory()->create();
    finishGameWithRightAnswers($user, 1);
    $open = startGame($user);
    play($open['id'], 'quickfire/answer', ['index' => 0, 'option' => puzzlesOf($open['id'], Game::Quickfire)[0]->solution['answer_index']])->assertOk();

    $this->getJson('/api/me/stats')->assertOk()->assertExactJson(['played' => 1, 'best' => 10, 'average' => 10.0]);
});

it('leaves out the games of other players', function () {
    seedContent();
    finishGameWithRightAnswers(User::factory()->create(), 10);
    $user = User::factory()->create();
    finishGameWithRightAnswers($user, 1);

    $this->actingAs($user);
    $this->getJson('/api/me/stats')->assertOk()->assertExactJson(['played' => 1, 'best' => 10, 'average' => 10.0]);

    $this->actingAs(User::factory()->create());
    $this->getJson('/api/me/stats')->assertOk()->assertExactJson(['played' => 0, 'best' => null, 'average' => null]);
});

it('leaves out a finished duel play', function () {
    seedContent();
    $user = User::factory()->create();
    $set = RoundSet::query()->create(['kind' => RoundSetKind::Duel]);
    Play::query()->create(['user_id' => $user->id, 'round_set_id' => $set->id, 'started_at' => now(), 'total_score' => 150, 'finished_at' => now()]);
    $this->actingAs($user);

    $this->getJson('/api/me/stats')->assertOk()->assertExactJson(['played' => 0, 'best' => null, 'average' => null]);

    finishGameWithRightAnswers($user, 1);
    $this->getJson('/api/me/stats')->assertOk()->assertExactJson(['played' => 1, 'best' => 10, 'average' => 10.0]);
});

it('rounds the average to one decimal', function () {
    seedContent();
    $user = User::factory()->create();
    finishGameWithRightAnswers($user, 1);
    finishGameWithRightAnswers($user, 1);
    finishGameWithRightAnswers($user, 2);

    $this->getJson('/api/me/stats')->assertOk()->assertExactJson(['played' => 3, 'best' => 20, 'average' => 13.3]);
});

it('leaves out the finished play of a running battle', function () {
    seedContent();
    $a = User::factory()->create();
    $b = User::factory()->create();
    $duel = startDuel($a, $b);
    duelScore($duel, $a, 3);
    duelFinish($duel, $a);

    $this->actingAs($a);
    $this->getJson('/api/me/stats')->assertOk()->assertExactJson(['played' => 0, 'best' => null, 'average' => null]);
    expect($this->getJson('/api/me/games')->assertOk()->json('data'))->toBe([]);
});
