<?php

use App\Accounts\AccountDeleter;
use App\Enums\NotificationType;
use App\Events\Realtime\NotificationCreated;
use App\Events\Realtime\NotificationUpdated;
use App\Jobs\Versus\ExpireInvite;
use App\Models\Notification;
use App\Models\User;
use App\Versus\VersusService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->a = User::factory()->create(['name' => 'Ann Alpha']);
    $this->b = User::factory()->create(['name' => 'Ben Beta']);
    $this->presence->online($this->b->id);
    $this->versus = app(VersusService::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('stores one bell entry for a delivered invite, with ids and no name', function () {
    Event::fake([NotificationCreated::class]);

    $invite = $this->versus->challenge($this->a, (string) $this->b->id);

    $notification = Notification::query()->sole();
    expect($notification->notifiable_id)->toBe($this->b->id)
        ->and($notification->type)->toBe(NotificationType::Invite)
        ->and($notification->data)->toBe(['invite_id' => $invite->id, 'challenger_id' => $this->a->id, 'outcome' => null])
        ->and($invite->fresh()->notification_id)->toBe($notification->id)
        ->and($notification->payload()['text'])->toBe('Ann Alpha challenged you.')
        ->and($notification->payload()['actions'])->toBe(['accept', 'decline'])
        ->and($notification->payload()['link'])->toBe('/versus');

    $item = $this->actingAs($this->b)->getJson('/api/notifications')->assertOk()->json('data.0');
    expect($item['actions'])->toBe(['accept', 'decline'])
        ->and($item['link'])->toBe('/versus');
    Event::assertDispatchedTimes(NotificationCreated::class, 1);
    Event::assertDispatched(NotificationCreated::class, fn ($e) => $e->userId === $this->b->id);
});

it('sets the outcome of the entry when the invite is accepted, declined, withdrawn or expires', function (string $how, string $outcome, string $text) {
    seedContent();
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
    $invite = $this->versus->challenge($this->a, (string) $this->b->id);
    Event::fake([NotificationUpdated::class]);

    match ($how) {
        'accept' => $this->versus->accept($invite, $this->b),
        'decline' => $this->versus->decline($invite, $this->b),
        'cancel' => $this->versus->cancel($invite, $this->a),
        'expire' => (function () use ($invite) {
            $this->travelTo(Carbon::parse('2026-12-02 10:00:15'));
            runJob(new ExpireInvite($invite->id));
        })(),
    };

    $notification = Notification::query()->sole();
    expect($notification->data['outcome'])->toBe($outcome)
        ->and($notification->data['invite_id'])->toBe($invite->id)
        ->and($notification->payload()['text'])->toBe("Ann Alpha challenged you. {$text}")
        ->and($notification->payload()['actions'])->toBe([])
        ->and($notification->payload()['link'])->toBe('/versus');
    Event::assertDispatchedTimes(NotificationUpdated::class, 1);
})->with([
    ['accept', 'accepted', 'Accepted.'],
    ['decline', 'declined', 'Declined.'],
    ['cancel', 'withdrawn', 'Withdrawn.'],
    ['expire', 'expired', 'Expired.'],
]);

it('offers no actions after a second answer to a declined invite', function () {
    $invite = $this->versus->challenge($this->a, (string) $this->b->id);
    $this->actingAs($this->b)->postJson("/api/versus/invites/{$invite->id}/decline")->assertOk();

    $this->postJson("/api/versus/invites/{$invite->id}/accept")->assertConflict();

    $item = $this->getJson('/api/notifications')->assertOk()->json('data.0');
    expect($item['actions'])->toBe([])
        ->and($item['text'])->toBe('Ann Alpha challenged you. Declined.');
});

it('creates no entry for a refused challenge', function () {
    $this->presence->offline($this->b->id);
    $this->actingAs($this->a)->postJson('/api/versus/invites', ['player' => (string) $this->b->id])->assertConflict();
    $this->actingAs($this->a)->postJson('/api/versus/invites', ['player' => (string) $this->a->id])->assertStatus(422);
    $this->actingAs($this->a)->postJson('/api/versus/invites', ['player' => 'nobody@example.com'])->assertNotFound();

    expect(Notification::query()->count())->toBe(0);
});

it('creates an entry for a Rematch invite the same way', function () {
    $duel = startDuel($this->a, $this->b);
    $this->versus->forfeit($this->a);
    Notification::query()->delete();

    $this->actingAs($this->a)->postJson("/api/versus/duels/{$duel->id}/rematch")->assertCreated();

    $notification = Notification::query()->sole();
    expect($notification->notifiable_id)->toBe($this->b->id)
        ->and($notification->payload()['text'])->toBe('Ann Alpha challenged you.');
});

it('does nothing when the entry was pruned', function () {
    $invite = $this->versus->challenge($this->a, (string) $this->b->id);
    Notification::query()->delete();
    Event::fake([NotificationUpdated::class]);

    $this->versus->decline($invite, $this->b);

    expect($invite->fresh()->status->value)->toBe('declined')
        ->and(Notification::query()->count())->toBe(0);
    Event::assertNotDispatched(NotificationUpdated::class);
});

it('reads Deleted player in the entry after the challenger deleted the account', function () {
    $this->versus->challenge($this->a, (string) $this->b->id);

    app(AccountDeleter::class)->delete($this->a);

    $notification = Notification::query()->sole();
    expect($notification->payload()['text'])->toBe('Deleted player challenged you. Withdrawn.')
        ->and($notification->data['outcome'])->toBe('withdrawn');
});

it('loads the names of the list in one query', function () {
    $d = User::factory()->create(['name' => 'Dee Delta']);
    $first = $this->versus->challenge($this->a, (string) $this->b->id);
    $this->versus->cancel($first, $this->a);
    $this->travel(1)->seconds();
    $this->versus->challenge($d, (string) $this->b->id);

    DB::enableQueryLog();
    $response = $this->actingAs($this->b)->getJson('/api/notifications')->assertOk();
    $nameQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from `users`') && str_contains($q['query'], '`id` in'));

    expect(array_column($response->json('data'), 'text'))->toBe(['Dee Delta challenged you.', 'Ann Alpha challenged you. Withdrawn.'])
        ->and($nameQueries)->toHaveCount(1);
});
