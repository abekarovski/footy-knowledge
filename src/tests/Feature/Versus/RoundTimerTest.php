<?php

use App\Enums\DuelStatus;
use App\Enums\Game;
use App\Models\User;
use Illuminate\Support\Carbon;

beforeEach(function () {
    seedContent();
    $this->travelTo(Carbon::parse('2026-12-07 10:00:00'));
    $this->a = User::factory()->create(['name' => 'Ann Alpha']);
    $this->b = User::factory()->create(['name' => 'Ben Beta']);
    $this->duel = startDuel($this->a, $this->b);
    $this->playA = duelPlayOf($this->duel, $this->a);
    $this->playB = duelPlayOf($this->duel, $this->b);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('closes the round of one player on their own clock and leaves the opponent round open', function () {
    $this->actingAs($this->a);
    play($this->playA->id, 'quickfire/start')->assertOk();
    $puzzle = puzzlesOf($this->playA->id, Game::Quickfire)[0];
    play($this->playA->id, 'quickfire/answer', ['index' => 0, 'option' => $puzzle->solution['answer_index']])->assertOk();

    $this->travel(63)->seconds();
    $mine = $this->getJson("/api/games/{$this->playA->id}")->assertOk()->json()['rounds']['quickfire'];

    expect($mine['completed'])->toBeTrue()
        ->and($mine['view']['timed_out'])->toBeTrue()
        ->and($mine['score'])->toBe(10);

    $this->actingAs($this->b);
    $theirs = $this->getJson("/api/games/{$this->playB->id}")->assertOk()->json()['rounds']['quickfire'];
    expect($theirs['completed'])->toBeFalse()
        ->and($theirs['view']['play_ends_at'])->toBeNull()
        ->and($theirs['view']['timed_out'])->toBeFalse();

    play($this->playB->id, 'quickfire/answer', ['index' => 0, 'option' => 0])->assertOk();
    expect($this->duel->fresh()->status)->toBe(DuelStatus::Active);
});

it('keeps the clock of an away player running on server time', function () {
    $this->actingAs($this->a);
    $started = play($this->playA->id, 'quickfire/start')->assertOk()->json()['rounds']['quickfire']['view']['play_ends_at'];
    // No heartbeat and no socket (the fake presence says offline) for the whole minute.
    $this->travel(63)->seconds();

    $round = $this->getJson("/api/games/{$this->playA->id}")->assertOk()->json()['rounds']['quickfire'];

    expect($round['completed'])->toBeTrue()
        ->and($round['view']['timed_out'])->toBeTrue()
        ->and($round['view']['play_ends_at'])->toBe($started)
        ->and(playRoundOf($this->playA->id, Game::Quickfire)->state['play_ends_at'])->toBe($started);
});

it('tells the opponent only that the round is completed, nothing of the clock or the questions', function () {
    $this->actingAs($this->a);
    play($this->playA->id, 'quickfire/start')->assertOk();
    $puzzle = puzzlesOf($this->playA->id, Game::Quickfire)[0];
    $this->travel(63)->seconds();
    $this->getJson("/api/games/{$this->playA->id}")->assertOk();

    $this->actingAs($this->b);
    $response = $this->getJson('/api/versus/current/duel')->assertOk();

    expect($response->json('opponent.rounds.quickfire.completed'))->toBeTrue()
        ->and($response->getContent())->not->toContain('play_ends_at')
        ->and($response->getContent())->not->toContain('timed_out')
        ->and($response->getContent())->not->toContain('"options"')
        ->and($response->getContent())->not->toContain($puzzle->content['question']);
});
