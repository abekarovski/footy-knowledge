<?php

use App\Enums\DuelEndReason;
use App\Jobs\Versus\CheckPresence;
use App\Jobs\Versus\ForfeitIfAway;
use App\Models\User;
use App\Versus\DuelReferee;
use App\Versus\VersusService;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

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
    $this->getJson('/api/me/stats')->assertOk()->assertJsonPath('played', 1)->assertJsonPath('best', 10)->assertJsonPath('average', 10.0)
        ->assertJsonPath('points', 10)->assertJsonPath('games.quickfire.plays', 1);
    expect($this->getJson('/api/me/games')->assertOk()->json('data'))->toHaveCount(1)
        ->and($this->getJson('/api/leaderboard')->assertOk()->json('data'))->toHaveCount(1);
    $this->actingAs($this->b);
    $this->getJson('/api/me/stats')->assertOk()->assertJsonPath('played', 0)->assertJsonPath('best', null)->assertJsonPath('average', null)
        ->assertJsonPath('points', 0);
    expect($this->getJson('/api/me/games')->json('data'))->toBe([]);
});

it('keeps a solo match in progress out of the versus stats', function () {
    $duel = startDuel($this->a, $this->b);
    duelScore($duel, $this->a, 1);

    $this->actingAs($this->a)->getJson('/api/me/versus/stats')->assertOk()
        ->assertExactJson(['played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0, 'points' => 0]);
});

it('carries the battle totals in my stats', function () {
    finishedDuel($this->a, $this->b, 5, 2);   // a wins 50-20
    finishedDuel($this->a, $this->b, 3, 3);   // draw 30-30
    finishedDuel($this->b, $this->a, 4, 1);   // a loses 10-40

    foreach ([$this->a, $this->b] as $user) {
        $totals = $this->actingAs($user)->getJson('/api/me/versus/stats')->assertOk()->json();
        $versus = $this->getJson('/api/me/stats')->assertOk()->json('versus');

        expect($versus)->toBe([
            ...Arr::only($totals, ['played', 'won', 'drawn', 'lost']),
            'win_rate' => 33,
            'points' => $totals['points'],
        ]);
    }
});

it('rounds the win rate and gives none without a battle', function () {
    $this->actingAs($this->a)->getJson('/api/me/stats')->assertOk()->assertJsonPath('versus.win_rate', null);

    finishedDuel($this->a, $this->b, 5, 2);
    finishedDuel($this->a, $this->b, 4, 1);
    finishedDuel($this->a, $this->b, 1, 2);

    $this->actingAs($this->a)->getJson('/api/me/stats')->assertOk()->assertJsonPath('versus.win_rate', 67);
    $this->actingAs($this->b)->getJson('/api/me/stats')->assertOk()->assertJsonPath('versus.win_rate', 33);
});

it('lists the last five outcomes newest first', function () {
    // Oldest first: the draw is the sixth battle back, so it is not in the form.
    foreach ([[2, 2], [3, 1], [1, 3], [3, 1], [3, 1], [1, 3]] as [$x, $y]) {
        finishedDuel($this->a, $this->b, $x, $y);
        $this->travel(5)->seconds();
    }

    $this->actingAs($this->a)->getJson('/api/me/stats')->assertOk()
        ->assertJsonPath('form', ['loss', 'win', 'win', 'loss', 'win']);
    $this->actingAs($this->b)->getJson('/api/me/stats')->assertOk()
        ->assertJsonPath('form', ['win', 'loss', 'loss', 'win', 'loss']);
});

it('reads a forfeit as forfeit for the player who left', function () {
    $first = startDuel($this->a, $this->b);
    duelScore($first, $this->a, 10);
    $this->versus->forfeit($this->a);
    $this->travel(5)->seconds();
    $second = startDuel($this->a, $this->b);
    duelScore($second, $this->b, 2);
    app(DuelReferee::class)->declare($second, DuelEndReason::Disconnect, $this->b);

    $this->actingAs($this->a)->getJson('/api/me/stats')->assertOk()
        ->assertJsonPath('form', ['win', 'forfeit'])->assertJsonPath('versus.lost', 1);
    $this->actingAs($this->b)->getJson('/api/me/stats')->assertOk()
        ->assertJsonPath('form', ['forfeit', 'win'])->assertJsonPath('versus.lost', 1);
});

it('leaves an abandoned battle out of versus and form', function () {
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
    $duel = startDuel($this->a, $this->b);
    duelScore($duel, $this->a, 2);
    // Both drop and neither is back at the end of the reconnect window.
    $this->presence->offline($this->a->id, $this->b->id);
    runJob(new CheckPresence($this->a->id, now()->getTimestampMs()));
    runJob(new CheckPresence($this->b->id, now()->getTimestampMs()));
    $this->travelTo(Carbon::parse('2026-12-02 10:00:30'));
    runJob(new ForfeitIfAway($duel->id, $this->a->id));
    expect($duel->fresh()->end_reason)->toBe(DuelEndReason::Abandoned);

    foreach ([$this->a, $this->b] as $user) {
        $this->actingAs($user)->getJson('/api/me/stats')->assertOk()
            ->assertJsonPath('versus.played', 0)->assertJsonPath('versus.points', 0)
            ->assertJsonPath('versus.win_rate', null)->assertJsonPath('form', []);
        expect($this->getJson('/api/me/versus')->assertOk()->json('data'))->toHaveCount(1);
    }
});
