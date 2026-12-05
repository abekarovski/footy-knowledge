<?php

use App\Enums\DuelEndReason;
use App\Models\User;
use App\Versus\DuelReferee;
use App\Versus\VersusService;

beforeEach(function () {
    seedContent();
    $this->a = User::factory()->create(['name' => 'Ann Alpha']);
    $this->b = User::factory()->create(['name' => 'Ben Beta']);
    $this->versus = app(VersusService::class);
});

/** A finished battle: a scores $x Quickfire answers, b scores $y, both open Full Time. */
function finishedDuel(User $a, User $b, int $x, int $y): App\Models\Duel
{
    $duel = startDuel($a, $b);
    duelScore($duel, $a, $x);
    duelScore($duel, $b, $y);
    duelFinish($duel, $a);
    duelFinish($duel, $b);

    return $duel;
}

it('counts played, won, drawn, lost and points over the finished battles', function () {
    finishedDuel($this->a, $this->b, 5, 2);   // a wins 50-20
    finishedDuel($this->a, $this->b, 3, 3);   // draw 30-30
    finishedDuel($this->b, $this->a, 4, 1);   // a loses 10-40
    $open = startDuel($this->a, $this->b);    // running: not counted
    expect($open->status->value)->toBe('active');

    $this->actingAs($this->a)->getJson('/api/me/versus/stats')->assertOk()
        ->assertExactJson(['played' => 3, 'won' => 1, 'drawn' => 1, 'lost' => 1, 'points' => 90]);
    $this->actingAs($this->b)->getJson('/api/me/versus/stats')->assertOk()
        ->assertExactJson(['played' => 3, 'won' => 1, 'drawn' => 1, 'lost' => 1, 'points' => 90]);
});

it('counts a forfeit and a reconnect timeout as a loss of the player who left', function () {
    $first = startDuel($this->a, $this->b);
    duelScore($first, $this->a, 10);
    $this->versus->forfeit($this->a);
    $second = startDuel($this->a, $this->b);
    duelScore($second, $this->b, 2);
    app(DuelReferee::class)->declare($second, DuelEndReason::Disconnect, $this->b);

    $this->actingAs($this->a)->getJson('/api/me/versus/stats')->assertOk()
        ->assertExactJson(['played' => 2, 'won' => 1, 'drawn' => 0, 'lost' => 1, 'points' => 100]);
    $this->actingAs($this->b)->getJson('/api/me/versus/stats')->assertOk()
        ->assertExactJson(['played' => 2, 'won' => 1, 'drawn' => 0, 'lost' => 1, 'points' => 20]);
    $rows = $this->getJson('/api/me/versus')->assertOk()->json('data');
    expect(array_column($rows, 'outcome'))->toBe(['forfeit', 'win']);
    $rows = $this->actingAs($this->a)->getJson('/api/me/versus')->json('data');
    expect(array_column($rows, 'outcome'))->toBe(['win', 'forfeit'])
        ->and(array_column($rows, 'reason'))->toBe(['disconnect', 'forfeit']);
});

it('leaves versus plays out of the match stats, the games list and the leaderboard', function () {
    finishedDuel($this->a, $this->b, 10, 10);
    $solo = startGame($this->a);
    play($solo['id'], 'quickfire/answer', ['index' => 0, 'option' => puzzlesOf($solo['id'], App\Enums\Game::Quickfire)[0]->solution['answer_index']])->assertOk();
    play($solo['id'], 'finish')->assertOk();

    $this->actingAs($this->a);
    $this->getJson('/api/me/stats')->assertOk()->assertJsonPath('played', 1)->assertJsonPath('best', 10)->assertJsonPath('average', 10.0);
    expect($this->getJson('/api/me/games')->assertOk()->json('data'))->toHaveCount(1)
        ->and($this->getJson('/api/leaderboard')->assertOk()->json('data'))->toHaveCount(1);
    $this->actingAs($this->b);
    $this->getJson('/api/me/stats')->assertOk()->assertJsonPath('played', 0)->assertJsonPath('best', null)->assertJsonPath('average', null);
    expect($this->getJson('/api/me/games')->json('data'))->toBe([]);
});

it('keeps a solo match in progress out of the versus stats', function () {
    $duel = startDuel($this->a, $this->b);
    duelScore($duel, $this->a, 1);

    $this->actingAs($this->a)->getJson('/api/me/versus/stats')->assertOk()
        ->assertExactJson(['played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0, 'points' => 0]);
});
