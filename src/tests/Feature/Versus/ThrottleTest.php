<?php

use App\Models\DuelInvite;
use App\Models\User;
use App\Versus\VersusService;

beforeEach(function () {
    $this->a = User::factory()->create(['name' => 'Ann Alpha']);
    $this->b = User::factory()->create(['name' => 'Ben Beta']);
    $this->presence->online($this->b->id);
});

/** A sends B an invite and cancels it, so the next one is not refused for a waiting challenge. */
function inviteAndCancel(User $a, User $b): void
{
    $id = test()->actingAs($a)->postJson('/api/versus/invites', ['player' => (string) $b->id])->assertCreated()->json('id');
    test()->postJson("/api/versus/invites/{$id}/cancel")->assertOk();
}

it('lets a player create 5 invites a minute and refuses the sixth with no invite', function () {
    for ($i = 0; $i < 5; $i++) {
        inviteAndCancel($this->a, $this->b);
    }

    $this->postJson('/api/versus/invites', ['player' => (string) $this->b->id])->assertStatus(429);

    expect(DuelInvite::query()->count())->toBe(5);
});

it('counts the refused attempts too', function () {
    for ($i = 0; $i < 5; $i++) {
        $this->actingAs($this->a)->postJson('/api/versus/invites', ['player' => '999999'])->assertNotFound();
    }

    $this->postJson('/api/versus/invites', ['player' => (string) $this->b->id])->assertStatus(429);

    expect(DuelInvite::query()->count())->toBe(0);
});

it('counts each player on their own', function () {
    for ($i = 0; $i < 5; $i++) {
        inviteAndCancel($this->a, $this->b);
    }
    $c = User::factory()->create();

    $this->actingAs($c)->postJson('/api/versus/invites', ['player' => (string) $this->b->id])->assertCreated();
});

it('shares the counter between invites and Rematches', function () {
    seedContent();
    $duel = startDuel($this->a, $this->b);
    app(VersusService::class)->forfeit($this->a);
    for ($i = 0; $i < 4; $i++) {
        inviteAndCancel($this->a, $this->b);
    }

    // The fifth request is a Rematch.
    $id = $this->actingAs($this->a)->postJson("/api/versus/duels/{$duel->id}/rematch")->assertCreated()->json('id');
    $this->postJson("/api/versus/invites/{$id}/cancel")->assertOk();

    $this->postJson('/api/versus/invites', ['player' => (string) $this->b->id])->assertStatus(429);
    $this->postJson("/api/versus/duels/{$duel->id}/rematch")->assertStatus(429);
    expect(DuelInvite::query()->where('rematch_of_duel_id', $duel->id)->count())->toBe(1);
});
