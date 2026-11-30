<?php

use App\Enums\DuelEndReason;
use App\Jobs\Versus\CheckPresence;
use App\Models\User;
use Illuminate\Support\Carbon;

beforeEach(function () {
    seedContent();
    $this->a = User::factory()->create(['name' => 'Ann Alpha']);
    $this->b = User::factory()->create(['name' => 'Ben Beta']);
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
    $this->duel = startDuel($this->a, $this->b);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('is not there outside a local environment', function () {
    duelFinish($this->duel, $this->a);

    $this->actingAs($this->a)->postJson("/api/dev/versus/duels/{$this->duel->id}/expire", ['timer' => 'finish'])->assertNotFound();

    expect($this->duel->fresh()->end_reason)->toBeNull();
});

it('declares the battle at the finish deadline now, in a local environment', function () {
    $this->app['env'] = 'local';
    duelScore($this->duel, $this->b, 2);
    duelFinish($this->duel, $this->a);

    $response = $this->actingAs($this->a)->postJson("/api/dev/versus/duels/{$this->duel->id}/expire", ['timer' => 'finish'])->assertOk();

    expect($response->json('status'))->toBe('finished')
        ->and($response->json('result.reason'))->toBe('deadline')
        ->and($response->json('now'))->toBeInt()
        ->and($this->duel->fresh()->end_reason)->toBe(DuelEndReason::Deadline)
        ->and($this->duel->fresh()->winner_id)->toBe($this->b->id);
});

it('answers 409 when the finish timer is not set yet', function () {
    $this->app['env'] = 'local';

    $this->actingAs($this->a)->postJson("/api/dev/versus/duels/{$this->duel->id}/expire", ['timer' => 'finish'])->assertConflict();
    $this->actingAs($this->a)->postJson("/api/dev/versus/duels/{$this->duel->id}/expire", ['timer' => 'away'])->assertConflict();

    expect($this->duel->fresh()->end_reason)->toBeNull();
});

it('declares a disconnect at the reconnect deadline now, for the player given or the one away', function () {
    $this->app['env'] = 'local';
    $this->presence->online($this->a->id);
    $this->presence->offline($this->b->id);
    runJob(new CheckPresence($this->b->id, now()->getTimestampMs()));

    $response = $this->actingAs($this->a)->postJson("/api/dev/versus/duels/{$this->duel->id}/expire", ['timer' => 'away', 'user_id' => $this->b->id])->assertOk();

    expect($response->json('result.reason'))->toBe('disconnect')
        ->and($response->json('result.forfeited_by'))->toBe($this->b->id)
        ->and($response->json('result.outcome'))->toBe('win');
});

it('declares an abandoned battle when both are away, without a player given', function () {
    $this->app['env'] = 'local';
    $this->presence->offline($this->a->id, $this->b->id);
    runJob(new CheckPresence($this->a->id, now()->getTimestampMs()));
    runJob(new CheckPresence($this->b->id, now()->getTimestampMs()));

    // The first window alone decides nothing while the other is still running; the second one abandons the battle.
    $this->actingAs($this->a)->postJson("/api/dev/versus/duels/{$this->duel->id}/expire", ['timer' => 'away'])
        ->assertOk()->assertJsonPath('status', 'active');
    $this->actingAs($this->a)->postJson("/api/dev/versus/duels/{$this->duel->id}/expire", ['timer' => 'away', 'user_id' => $this->b->id])
        ->assertOk()->assertJsonPath('result.reason', 'abandoned')->assertJsonPath('result.outcome', 'abandoned');
});

it('refuses a third player and a bad timer', function () {
    $this->app['env'] = 'local';
    $c = User::factory()->create();

    $this->actingAs($c)->postJson("/api/dev/versus/duels/{$this->duel->id}/expire", ['timer' => 'finish'])->assertForbidden();
    $this->actingAs($this->a)->postJson("/api/dev/versus/duels/{$this->duel->id}/expire", ['timer' => 'nope'])->assertStatus(422);
    $this->actingAs($this->a)->postJson("/api/dev/versus/duels/{$this->duel->id}/expire", ['timer' => 'away', 'user_id' => $c->id])->assertStatus(422);
});
