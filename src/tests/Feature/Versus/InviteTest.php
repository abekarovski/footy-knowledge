<?php

use App\Enums\DuelInviteStatus;
use App\Enums\NotificationType;
use App\Events\Realtime\VersusInviteChanged;
use App\Models\Duel;
use App\Models\DuelInvite;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    $this->a = User::factory()->create(['name' => 'Ann Alpha', 'email' => 'ann@example.com']);
    $this->b = User::factory()->create(['name' => 'Ben Beta', 'email' => 'ben@example.com']);
    $this->c = User::factory()->create(['name' => 'Cat Gamma', 'email' => 'cat@example.com']);
    $this->presence->online($this->b->id, $this->c->id);
});

afterEach(function () {
    Carbon::setTestNow();
});

function challengeAs(User $from, string $player)
{
    return test()->actingAs($from)->postJson('/api/versus/invites', ['player' => $player]);
}

it('creates a pending invite by email and tells both players', function () {
    Mail::fake();
    Event::fake([VersusInviteChanged::class]);
    $this->freezeTime();

    $response = challengeAs($this->a, 'ben@example.com')->assertCreated();

    $invite = DuelInvite::query()->sole();
    expect($invite->status)->toBe(DuelInviteStatus::Pending)
        ->and($invite->challenger_id)->toBe($this->a->id)
        ->and($invite->opponent_id)->toBe($this->b->id)
        ->and($invite->expires_at->getTimestamp())->toBe(now()->startOfSecond()->addSeconds(15)->getTimestamp())
        ->and($invite->rematch_of_duel_id)->toBeNull()
        ->and(array_keys($response->json()))->toBe(['id', 'status', 'role', 'challenger', 'opponent', 'expires_at_ms', 'duel_id', 'now'])
        ->and($response->json('status'))->toBe('pending')
        ->and($response->json('role'))->toBe('challenger')
        ->and($response->json('challenger'))->toBe(['id' => $this->a->id, 'name' => 'Ann Alpha'])
        ->and($response->json('opponent'))->toBe(['id' => $this->b->id, 'name' => 'Ben Beta'])
        ->and($response->json('expires_at_ms'))->toBe($invite->expires_at->getTimestampMs())
        ->and($response->json('duel_id'))->toBeNull()
        ->and($response->json('now'))->toBe(now()->getTimestampMs());

    Event::assertDispatchedTimes(VersusInviteChanged::class, 2);
    $roles = [];
    Event::assertDispatched(VersusInviteChanged::class, function (VersusInviteChanged $event) use (&$roles) {
        $roles[$event->userId] = $event->broadcastWith()['role'];

        return array_keys($event->broadcastWith()) === ['id', 'status', 'role', 'challenger', 'opponent', 'expires_at_ms', 'duel_id'];
    });
    expect($roles)->toBe([$this->a->id => 'challenger', $this->b->id => 'opponent']);
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
});

it('names both events versus.invite on the private channel of the player', function () {
    $event = new VersusInviteChanged($this->b->id, ['id' => 1]);

    expect($event->broadcastAs())->toBe('versus.invite')
        ->and($event->broadcastWith())->toBe(['id' => 1])
        ->and($event->broadcastOn()[0]->name)->toBe('private-users.'.$this->b->id);
});

it('creates a pending invite by player id, trimmed, and an email in any letter case', function () {
    challengeAs($this->a, ' '.$this->b->id.' ')->assertCreated()->assertJsonPath('opponent.id', $this->b->id);
    DuelInvite::query()->delete();

    challengeAs($this->a, 'BEN@Example.COM ')->assertCreated()->assertJsonPath('opponent.id', $this->b->id);
});

it('answers No player found for an unknown email, an unknown id and a deleted account', function (string $player) {
    $deleted = User::factory()->create(['email' => 'gone@example.com']);
    $deleted->delete();

    challengeAs($this->a, str_replace(['DELETED_ID'], [(string) $deleted->id], $player))
        ->assertNotFound()->assertExactJson(['message' => 'No player found.']);

    expect(DuelInvite::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
})->with(['nobody@example.com', '999999', 'gone@example.com', 'DELETED_ID', '99999999999999999999999']);

it('refuses a challenge to yourself by email and by id', function (string $player) {
    challengeAs($this->a, $player === 'id' ? (string) $this->a->id : 'ann@example.com')
        ->assertStatus(422)->assertExactJson(['message' => 'You cannot challenge yourself.']);

    expect(DuelInvite::query()->count())->toBe(0);
})->with(['id', 'email']);

it('refuses a challenge without a player', function () {
    $this->actingAs($this->a)->postJson('/api/versus/invites', [])->assertStatus(422)->assertJsonValidationErrors('player');
    $this->actingAs($this->a)->postJson('/api/versus/invites', ['player' => ['x']])->assertStatus(422);
    $this->postJson('/api/versus/invites', ['player' => str_repeat('a', 300)])->assertStatus(422);
});

it('refuses a guest', function () {
    $this->postJson('/api/versus/invites', ['player' => 'ben@example.com'])->assertUnauthorized();
});

it('refuses a challenger who is in a battle', function () {
    startDuel($this->a, $this->c);

    challengeAs($this->a, 'ben@example.com')->assertConflict()->assertExactJson(['message' => 'You are in a battle.']);

    expect(DuelInvite::query()->where('opponent_id', $this->b->id)->count())->toBe(0);
});

it('refuses a challenger who has a challenge waiting, sent or received', function () {
    challengeAs($this->a, 'ben@example.com')->assertCreated();
    challengeAs($this->a, 'cat@example.com')->assertConflict()->assertExactJson(['message' => 'You already have a challenge waiting.']);

    // B holds the invite from A: B cannot challenge C either.
    challengeAs($this->b, 'cat@example.com')->assertConflict()->assertExactJson(['message' => 'You already have a challenge waiting.']);

    expect(DuelInvite::query()->count())->toBe(1);
});

it('refuses an invited player who is in a battle, busy or offline, with no invite and no bell entry', function () {
    $d = User::factory()->create(['name' => 'Dee Delta']);
    $e = User::factory()->create(['name' => 'Eve Epsilon']);
    $f = User::factory()->create(['name' => 'Fay Phi']);
    $this->presence->online($d->id, $e->id, $f->id);

    // C is in a battle with D.
    startDuel($this->c, $d);
    challengeAs($this->a, 'cat@example.com')->assertConflict()
        ->assertExactJson(['message' => 'Cat Gamma is in a battle.', 'reason' => 'battle']);

    // B has a pending invite from E (received), E has one sent: both are busy.
    challengeAs($e, 'ben@example.com')->assertCreated();
    challengeAs($this->a, 'ben@example.com')->assertConflict()
        ->assertExactJson(['message' => 'Ben Beta is busy.', 'reason' => 'busy']);
    challengeAs($this->a, (string) $e->id)->assertConflict()
        ->assertExactJson(['message' => 'Eve Epsilon is busy.', 'reason' => 'busy']);

    // F is offline, and unknown presence counts as offline.
    $this->presence->offline($f->id);
    challengeAs($this->a, (string) $f->id)->assertConflict()
        ->assertExactJson(['message' => 'Fay Phi is offline.', 'reason' => 'offline']);
    $this->presence->unknown($f->id);
    challengeAs($this->a, (string) $f->id)->assertConflict()
        ->assertExactJson(['message' => 'Fay Phi is offline.', 'reason' => 'offline']);

    expect(DuelInvite::query()->where('challenger_id', $this->a->id)->count())->toBe(0)
        ->and(Notification::query()->where('notifiable_id', $this->c->id)->count())->toBe(0)
        ->and(Notification::query()->where('notifiable_id', $f->id)->count())->toBe(0)
        ->and(Notification::query()->where('notifiable_id', $this->b->id)->count())->toBe(1);
});

it('refuses a challenge to a player who has sent a pending invite', function () {
    $e = User::factory()->create(['name' => 'Eve Epsilon']);
    $this->presence->online($e->id);
    challengeAs($this->b, (string) $e->id)->assertCreated();

    challengeAs($this->a, (string) $this->b->id)->assertConflict()
        ->assertExactJson(['message' => 'Ben Beta is busy.', 'reason' => 'busy']);

    expect(DuelInvite::query()->where('challenger_id', $this->a->id)->count())->toBe(0);
});

it('lets the invited player decline: both players are told and the bell entry says declined', function () {
    $invite = DuelInvite::query()->findOrFail(challengeAs($this->a, 'ben@example.com')->json('id'));
    Event::fake([VersusInviteChanged::class]);

    $response = $this->actingAs($this->b)->postJson("/api/versus/invites/{$invite->id}/decline")->assertOk();

    expect($response->json('status'))->toBe('declined')
        ->and($response->json('role'))->toBe('opponent')
        ->and($response->json())->toHaveKey('now')
        ->and($invite->fresh()->status)->toBe(DuelInviteStatus::Declined)
        ->and($invite->fresh()->answered_at)->not->toBeNull()
        ->and(Notification::query()->sole()->data['outcome'])->toBe('declined');
    Event::assertDispatchedTimes(VersusInviteChanged::class, 2);
    Event::assertDispatched(VersusInviteChanged::class, fn ($e) => $e->userId === $this->a->id && $e->broadcastWith()['status'] === 'declined');
});

it('refuses a decline by the challenger and by a third player', function () {
    $id = challengeAs($this->a, 'ben@example.com')->json('id');

    $this->actingAs($this->a)->postJson("/api/versus/invites/{$id}/decline")->assertForbidden();
    $this->actingAs($this->c)->postJson("/api/versus/invites/{$id}/decline")->assertForbidden();

    expect(DuelInvite::query()->sole()->status)->toBe(DuelInviteStatus::Pending);
});

it('lets the challenger cancel: withdrawn, and answering afterwards is refused with no battle', function () {
    seedContent();
    $id = challengeAs($this->a, 'ben@example.com')->json('id');

    $this->actingAs($this->a)->postJson("/api/versus/invites/{$id}/cancel")->assertOk()->assertJsonPath('status', 'withdrawn');

    expect(Notification::query()->sole()->data['outcome'])->toBe('withdrawn');
    $this->actingAs($this->b)->postJson("/api/versus/invites/{$id}/accept")
        ->assertConflict()->assertExactJson(['message' => 'This challenge is no longer open.']);
    $this->actingAs($this->b)->postJson("/api/versus/invites/{$id}/decline")
        ->assertConflict()->assertExactJson(['message' => 'This challenge is no longer open.']);
    $this->actingAs($this->a)->postJson("/api/versus/invites/{$id}/cancel")->assertConflict();
    expect(Duel::query()->count())->toBe(0);
});

it('refuses a cancel by the invited player', function () {
    $id = challengeAs($this->a, 'ben@example.com')->json('id');

    $this->actingAs($this->b)->postJson("/api/versus/invites/{$id}/cancel")->assertForbidden();
});

it('refuses an accept after a decline, with no battle', function () {
    seedContent();
    $id = challengeAs($this->a, 'ben@example.com')->json('id');
    $this->actingAs($this->b)->postJson("/api/versus/invites/{$id}/decline")->assertOk();

    $this->actingAs($this->b)->postJson("/api/versus/invites/{$id}/accept")
        ->assertConflict()->assertExactJson(['message' => 'This challenge is no longer open.']);

    expect(Duel::query()->count())->toBe(0);
});

it('expires an invite that is answered after expires_at, before the job ran', function () {
    seedContent();
    $id = challengeAs($this->a, 'ben@example.com')->json('id');
    $this->travel(16)->seconds();
    Event::fake([VersusInviteChanged::class]);

    $this->actingAs($this->b)->postJson("/api/versus/invites/{$id}/accept")
        ->assertConflict()->assertExactJson(['message' => 'This challenge is no longer open.']);

    expect(DuelInvite::query()->sole()->status)->toBe(DuelInviteStatus::Expired)
        ->and(Duel::query()->count())->toBe(0)
        ->and(Notification::query()->sole()->data['outcome'])->toBe('expired');
    Event::assertDispatchedTimes(VersusInviteChanged::class, 2);
});

it('does not let an overdue pending invite block a new challenge', function () {
    $first = challengeAs($this->a, 'ben@example.com')->json('id');
    $this->travel(16)->seconds();

    challengeAs($this->a, 'ben@example.com')->assertCreated();

    expect(DuelInvite::query()->findOrFail($first)->status)->toBe(DuelInviteStatus::Expired)
        ->and(DuelInvite::query()->pending()->count())->toBe(1)
        ->and(Notification::query()->where('notifiable_id', $this->b->id)->count())->toBe(2)
        ->and(Notification::query()->orderBy('created_at')->orderBy('id')->get()->pluck('data.outcome')->filter()->all())->toBe(['expired']);
});

it('keeps the accepted outcome on the bell entry when the invite is accepted', function () {
    seedContent();
    $id = challengeAs($this->a, 'ben@example.com')->json('id');

    $response = $this->actingAs($this->b)->postJson("/api/versus/invites/{$id}/accept")->assertCreated();

    expect(array_keys($response->json()))->toBe(['invite', 'duel', 'now'])
        ->and($response->json('invite.status'))->toBe('accepted')
        ->and($response->json('invite.duel_id'))->toBe($response->json('duel.id'))
        ->and(Notification::query()->sole()->data['outcome'])->toBe('accepted')
        ->and(Notification::query()->sole()->type)->toBe(NotificationType::Invite);
});

it('refuses an accept by the challenger and by a third player', function () {
    seedContent();
    $id = challengeAs($this->a, 'ben@example.com')->json('id');

    $this->actingAs($this->a)->postJson("/api/versus/invites/{$id}/accept")->assertForbidden();
    $this->actingAs($this->c)->postJson("/api/versus/invites/{$id}/accept")->assertForbidden();

    expect(Duel::query()->count())->toBe(0);
});

it('answers 404 for an unknown invite', function () {
    $this->actingAs($this->a)->postJson('/api/versus/invites/9999/accept')->assertNotFound();
});
