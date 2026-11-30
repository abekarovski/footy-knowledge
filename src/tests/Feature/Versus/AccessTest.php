<?php

use App\Enums\Game;
use App\Models\DuelInvite;
use App\Models\User;
use App\Versus\VersusService;

beforeEach(function () {
    seedContent();
    $this->a = User::factory()->create(['name' => 'Ann Alpha']);
    $this->b = User::factory()->create(['name' => 'Ben Beta']);
    $this->c = User::factory()->create(['name' => 'Cat Gamma']);
    $this->versus = app(VersusService::class);
});

it('refuses a third player the invite, the battle, the rematch and returns no battle data', function () {
    $duel = startDuel($this->a, $this->b);
    $this->presence->online($this->a->id);
    $this->versus->forfeit($this->b);
    $this->presence->online($this->b->id);
    $invite = $this->versus->challenge($this->a, (string) $this->b->id, $duel);

    $this->actingAs($this->c);
    foreach ([
        ['postJson', "/api/versus/invites/{$invite->id}/accept"],
        ['postJson', "/api/versus/invites/{$invite->id}/decline"],
        ['postJson', "/api/versus/invites/{$invite->id}/cancel"],
        ['getJson', "/api/versus/duels/{$duel->id}"],
        ['postJson', "/api/versus/duels/{$duel->id}/rematch"],
    ] as [$method, $uri]) {
        $response = $this->{$method}($uri)->assertForbidden();
        expect($response->getContent())->not->toContain('Ann Alpha')->not->toContain('Ben Beta')->not->toContain('total');
    }
    expect($invite->fresh()->status->value)->toBe('pending');
});

it('shows a third player nothing of a running battle', function () {
    $duel = startDuel($this->a, $this->b);

    $this->actingAs($this->c)->getJson('/api/versus/current')->assertOk()->assertJsonPath('duel', null)->assertJsonPath('invite', null);
    $this->getJson('/api/versus/current/duel')->assertNotFound()->assertExactJson(['message' => 'No battle in progress.']);
    $this->getJson('/api/versus/current/game')->assertNotFound()->assertExactJson(['message' => 'No battle in progress.']);
    $this->postJson('/api/versus/current/forfeit')->assertNotFound()->assertExactJson(['message' => 'No battle in progress.']);
    $this->getJson("/api/versus/duels/{$duel->id}")->assertForbidden();
    expect($duel->fresh()->status->value)->toBe('active');
});

it('answers 404 No battle in progress for a player whose battle is over', function () {
    startDuel($this->a, $this->b);
    $this->versus->forfeit($this->a);

    $this->actingAs($this->b)->getJson('/api/versus/current/duel')->assertNotFound()->assertExactJson(['message' => 'No battle in progress.']);
    $this->getJson('/api/versus/current/game')->assertNotFound();
    $this->postJson('/api/versus/current/forfeit')->assertNotFound()->assertExactJson(['message' => 'No battle in progress.']);
});

it('refuses the opponent and a third player the play of a player, on every route', function () {
    $duel = startDuel($this->a, $this->b);
    $playA = duelPlayOf($duel, $this->a);

    foreach ([$this->b, $this->c] as $other) {
        $this->actingAs($other);
        $this->getJson("/api/games/{$playA->id}")->assertForbidden();
        $this->postJson("/api/games/{$playA->id}/finish")->assertForbidden();
        $this->postJson("/api/games/{$playA->id}/quickfire/answer", ['index' => 0, 'option' => 0])->assertForbidden();
        $this->postJson("/api/games/{$playA->id}/longest-word/stop")->assertForbidden();
        $this->postJson("/api/games/{$playA->id}/steps/next")->assertForbidden();
        $this->postJson("/api/games/{$playA->id}/connections/match", ['left_id' => 0, 'right_id' => 'x'])->assertForbidden();
        $this->postJson("/api/games/{$playA->id}/associations/open", ['field' => 'A1'])->assertForbidden();
    }
    expect(playRoundOf($playA->id, Game::Quickfire)->state['index'])->toBe(0)
        ->and($playA->fresh()->isFinished())->toBeFalse();
});

it('answers 404 for an unknown battle', function () {
    $this->actingAs($this->a)->getJson('/api/versus/duels/9999')->assertNotFound();
    $this->postJson('/api/versus/duels/9999/rematch')->assertNotFound();
});

it('leaves a player who never played a battle with an empty history and stats', function () {
    $this->actingAs($this->c)->getJson('/api/me/versus')->assertOk()->assertJsonPath('data', [])->assertJsonPath('total', 0);
    $this->getJson('/api/me/versus/stats')->assertOk()->assertExactJson(['played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0, 'points' => 0]);
    expect(DuelInvite::query()->count())->toBe(0);
});
