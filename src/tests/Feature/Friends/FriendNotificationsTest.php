<?php

use App\Accounts\AccountDeleter;
use App\Enums\NotificationType;
use App\Events\Realtime\NotificationCreated;
use App\Friends\FriendGraph;
use App\Models\FriendRequest;
use App\Models\Friendship;
use App\Models\Notification;
use App\Models\User;
use App\Notifications\Notifier;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    // Sanctum treats requests from local-footy-knowledge.com as the SPA (session + CSRF).
    $this->withHeader('Referer', 'https://local-footy-knowledge.com');

    $this->me = User::factory()->create(['name' => 'Sam Keeper', 'email' => 'sam@example.com']);
    $this->ana = User::factory()->create(['name' => 'Ana Winger', 'email' => 'ana@example.com']);
    $this->actingAs($this->me);
});

afterEach(function () {
    Carbon::setTestNow();
});

function friendNotifRequest(User $from, User $to): FriendRequest
{
    return FriendRequest::query()->create(['sender_id' => $from->id, 'receiver_id' => $to->id]);
}

function friendNotifBefriend(User $a, User $b): void
{
    [$one, $two] = Friendship::pair($a->id, $b->id);
    Friendship::query()->create(['user_one_id' => $one, 'user_two_id' => $two]);
}

/**
 * The player's notification rows, newest first.
 *
 * @return list<Notification>
 */
function friendNotifRows(User $user): array
{
    return Notification::query()->where('notifiable_id', $user->id)
        ->orderByDesc('created_at')->orderByDesc('id')->get()->all();
}

/**
 * Every key of the value, at any depth (objects and arrays alike).
 *
 * @return list<string>
 */
function friendNotifKeys(mixed $value): array
{
    $decoded = json_decode((string) json_encode($value), true);
    $keys = [];
    $walk = function (mixed $node) use (&$walk, &$keys): void {
        if (! is_array($node)) {
            return;
        }
        foreach ($node as $key => $child) {
            $keys[] = (string) $key;
            $walk($child);
        }
    };
    $walk($decoded);

    return $keys;
}

/** The one NotificationCreated broadcast the fake queue holds. */
function friendNotifBroadcast(): NotificationCreated
{
    $pushed = Queue::pushed(BroadcastEvent::class, fn (BroadcastEvent $job) => $job->event instanceof NotificationCreated);
    expect($pushed)->toHaveCount(1);

    return $pushed->first()->event;
}

it('notifies the receiver of a new request and not the sender', function () {
    $this->postJson('/api/friends/requests', ['email' => 'ana@example.com'])->assertCreated();

    $request = FriendRequest::query()->sole();
    $rows = friendNotifRows($this->ana);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->type)->toBe(NotificationType::FriendRequest)
        ->and($rows[0]->data)->toBe(['request_id' => $request->id, 'user_id' => $this->me->id])
        ->and(friendNotifRows($this->me))->toBe([]);

    $item = $this->actingAs($this->ana)->getJson('/api/notifications')->assertOk()->json('data.0');
    expect(array_keys($item))->toBe(['id', 'type', 'text', 'data', 'created_at', 'read_at'])
        ->and($item['type'])->toBe('friend_request')
        ->and($item['text'])->toBe('Sam Keeper sent you a friend request.')
        ->and($item['data'])->toBe(['request_id' => $request->id, 'user_id' => $this->me->id])
        ->and($item['read_at'])->toBeNull();
});

it('notifies the original sender when the receiver accepts, and not the receiver', function () {
    $request = friendNotifRequest($this->me, $this->ana);

    $this->actingAs($this->ana)->postJson("/api/friends/requests/{$request->id}/accept")->assertOk();

    $rows = friendNotifRows($this->me);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->type)->toBe(NotificationType::FriendAccepted)
        ->and($rows[0]->data)->toBe(['request_id' => $request->id, 'user_id' => $this->ana->id])
        ->and(friendNotifRows($this->ana))->toBe([]);

    $item = $this->actingAs($this->me)->getJson('/api/notifications')->assertOk()->json('data.0');
    expect($item['type'])->toBe('friend_accepted')
        ->and($item['text'])->toBe('Ana Winger accepted your friend request.');
});

it('notifies the original sender when a send accepts their pending request, and not the new sender', function () {
    $theirs = friendNotifRequest($this->ana, $this->me);

    $this->postJson('/api/friends/requests', ['email' => 'ana@example.com'])
        ->assertOk()
        ->assertJsonPath('request.status', 'accepted');

    $rows = friendNotifRows($this->ana);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->type)->toBe(NotificationType::FriendAccepted)
        ->and($rows[0]->data)->toBe(['request_id' => $theirs->id, 'user_id' => $this->me->id])
        ->and($rows[0]->payload()['text'])->toBe('Sam Keeper accepted your friend request.')
        ->and(friendNotifRows($this->me))->toBe([])
        ->and(Notification::query()->where('type', NotificationType::FriendRequest)->count())->toBe(0);
});

it('notifies nobody on a decline, a cancel or a remove', function () {
    $declined = friendNotifRequest($this->ana, $this->me);
    $this->postJson("/api/friends/requests/{$declined->id}/decline")->assertOk();

    $cancelled = friendNotifRequest($this->me, $this->ana);
    $this->deleteJson("/api/friends/requests/{$cancelled->id}")->assertNoContent();

    friendNotifBefriend($this->me, $this->ana);
    $this->deleteJson("/api/friends/{$this->ana->id}")->assertNoContent();

    expect(Notification::query()->count())->toBe(0);
});

it('notifies nobody on a refused send', function () {
    $this->postJson('/api/friends/requests', ['email' => 'nobody@example.com'])->assertUnprocessable();
    $this->postJson('/api/friends/requests', ['user_id' => $this->me->id])->assertUnprocessable();

    $pending = friendNotifRequest($this->me, $this->ana);
    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['player' => FriendGraph::PENDING]);

    $pending->delete();
    friendNotifBefriend($this->me, $this->ana);
    $this->postJson('/api/friends/requests', ['email' => 'ana@example.com'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['player' => FriendGraph::ALREADY_FRIENDS]);

    expect(Notification::query()->count())->toBe(0);
});

it('writes the request notification in the same transaction as the request', function () {
    Queue::fake();
    Notification::created(fn () => throw new RuntimeException('boom'));

    expect(fn () => app(FriendGraph::class)->send($this->me, 'ana@example.com', null))
        ->toThrow(RuntimeException::class, 'boom');

    expect(FriendRequest::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
    Queue::assertNotPushed(BroadcastEvent::class);
});

it('writes the accepted notification in the same transaction as the friendship', function () {
    $request = friendNotifRequest($this->me, $this->ana);
    Queue::fake();
    Notification::created(fn () => throw new RuntimeException('boom'));

    expect(fn () => app(FriendGraph::class)->accept($this->ana, $request->id))
        ->toThrow(RuntimeException::class, 'boom');

    expect(FriendRequest::query()->find($request->id))->not->toBeNull()
        ->and(Friendship::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
    Queue::assertNotPushed(BroadcastEvent::class);
});

it('keeps the receiver at 50 notifications, the request the newest', function () {
    Queue::fake();
    $notifier = app(Notifier::class);
    for ($i = 0; $i < Notifier::KEEP; $i++) {
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00')->addSeconds($i));
        $notifier->send($this->ana, NotificationType::Test);
    }
    Carbon::setTestNow(Carbon::parse('2026-12-01 10:05:00'));

    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertCreated();

    $rows = friendNotifRows($this->ana);
    expect($rows)->toHaveCount(Notifier::KEEP)
        ->and($rows[0]->type)->toBe(NotificationType::FriendRequest);
});

it('broadcasts the request notification on the receiver\'s channel without an email', function () {
    Queue::fake();

    $this->postJson('/api/friends/requests', ['email' => 'ana@example.com'])->assertCreated();

    $event = friendNotifBroadcast();
    $payload = Notification::query()->sole()->payload();
    expect($event->broadcastOn())->toEqual([new PrivateChannel('users.'.$this->ana->id)])
        ->and($event->broadcastAs())->toBe('notification.created')
        ->and($event->broadcastWith()['text'])->toBe('Sam Keeper sent you a friend request.');
    foreach ([$event->broadcastWith(), $payload] as $body) {
        expect(friendNotifKeys($body))->not->toContain('email')
            ->and(json_encode($body))->not->toContain('sam@example.com')->not->toContain('ana@example.com');
    }
});

it('broadcasts the accepted notification on the original sender\'s channel without an email', function () {
    $request = friendNotifRequest($this->me, $this->ana);
    Queue::fake();

    $this->actingAs($this->ana)->postJson("/api/friends/requests/{$request->id}/accept")->assertOk();

    $event = friendNotifBroadcast();
    $payload = Notification::query()->sole()->payload();
    expect($event->broadcastOn())->toEqual([new PrivateChannel('users.'.$this->me->id)])
        ->and($event->broadcastAs())->toBe('notification.created')
        ->and($event->broadcastWith()['text'])->toBe('Ana Winger accepted your friend request.');
    foreach ([$event->broadcastWith(), $payload] as $body) {
        expect(friendNotifKeys($body))->not->toContain('email')
            ->and(json_encode($body))->not->toContain('sam@example.com')->not->toContain('ana@example.com');
    }
});

it('lists the request notifications newest first', function () {
    $bo = User::factory()->create(['name' => 'Bo Striker', 'email' => 'bo@example.com']);
    Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00'));
    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertCreated();
    Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:01'));
    $this->actingAs($bo)->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertCreated();

    $data = $this->actingAs($this->ana)->getJson('/api/notifications')->assertOk()->json('data');

    expect(array_column($data, 'text'))->toBe(['Bo Striker sent you a friend request.', 'Sam Keeper sent you a friend request.'])
        ->and(array_column($data, 'type'))->toBe(['friend_request', 'friend_request']);
});

/**
 * The player's FriendRequest rows for that request.
 *
 * @return list<Notification>
 */
function friendNotifRequestRows(User $user, int $requestId): array
{
    return array_values(array_filter(
        friendNotifRows($user),
        fn (Notification $n) => $n->type === NotificationType::FriendRequest && $n->data['request_id'] === $requestId,
    ));
}

/** A request from Bo, an open versus Invite and a Test: the rows a cancel or decline of another request must keep. */
function friendNotifOtherRows(User $receiver): User
{
    $bo = User::factory()->create(['name' => 'Bo Striker', 'email' => 'bo@example.com']);
    app(FriendGraph::class)->send($bo, null, $receiver->id);
    app(Notifier::class)->send($receiver, NotificationType::Invite, ['invite_id' => 1, 'challenger_id' => $bo->id, 'outcome' => null]);
    app(Notifier::class)->send($receiver, NotificationType::Test);

    return $bo;
}

/**
 * The types and data of the player's rows, sorted, to compare what a call left.
 *
 * @return list<string>
 */
function friendNotifSummary(User $user): array
{
    $rows = array_map(fn (Notification $n) => $n->type->value.' '.json_encode($n->data), friendNotifRows($user));
    sort($rows);

    return $rows;
}

it('deletes the receiver\'s request notification when the sender cancels, and keeps their other rows', function () {
    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertCreated();
    $request = FriendRequest::query()->where('sender_id', $this->me->id)->sole();
    friendNotifOtherRows($this->ana);
    $mine = 'friend_request '.json_encode(['request_id' => $request->id, 'user_id' => $this->me->id]);
    $others = array_values(array_diff(friendNotifSummary($this->ana), [$mine]));
    expect(friendNotifRequestRows($this->ana, $request->id))->toHaveCount(1);

    $this->deleteJson("/api/friends/requests/{$request->id}")->assertNoContent();

    expect(friendNotifRequestRows($this->ana, $request->id))->toBe([])
        ->and(friendNotifSummary($this->ana))->toBe($others)
        ->and($others)->toHaveCount(3);
});

it('deletes the request notification when the receiver declines, and keeps their other rows', function () {
    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertCreated();
    $request = FriendRequest::query()->where('sender_id', $this->me->id)->sole();
    friendNotifOtherRows($this->ana);
    $mine = 'friend_request '.json_encode(['request_id' => $request->id, 'user_id' => $this->me->id]);
    $others = array_values(array_diff(friendNotifSummary($this->ana), [$mine]));

    $this->actingAs($this->ana)->postJson("/api/friends/requests/{$request->id}/decline")->assertOk();

    expect(friendNotifRequestRows($this->ana, $request->id))->toBe([])
        ->and(friendNotifSummary($this->ana))->toBe($others)
        ->and($others)->toHaveCount(3);
});

it('keeps the request notification when the receiver accepts', function () {
    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertCreated();
    $request = FriendRequest::query()->sole();

    $this->actingAs($this->ana)->postJson("/api/friends/requests/{$request->id}/accept")->assertOk();

    expect(friendNotifRequestRows($this->ana, $request->id))->toHaveCount(1);
});

it('keeps the request notification of a request a send accepts', function () {
    $this->actingAs($this->ana)->postJson('/api/friends/requests', ['user_id' => $this->me->id])->assertCreated();
    $theirs = FriendRequest::query()->sole();

    $this->actingAs($this->me)->postJson('/api/friends/requests', ['user_id' => $this->ana->id])
        ->assertOk()
        ->assertJsonPath('request.status', 'accepted');

    expect(friendNotifRequestRows($this->me, $theirs->id))->toHaveCount(1);
});

it('deletes nothing on a cancel or decline that is not found', function () {
    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertCreated();
    $request = FriendRequest::query()->sole();
    $before = Notification::query()->count();

    // The sender can't decline, the receiver can't cancel, and an unknown id is no request.
    $this->postJson("/api/friends/requests/{$request->id}/decline")->assertNotFound();
    $this->postJson('/api/friends/requests/999999/decline')->assertNotFound();
    $this->actingAs($this->ana)->deleteJson("/api/friends/requests/{$request->id}")->assertNotFound();
    $this->deleteJson('/api/friends/requests/999999')->assertNotFound();

    expect(Notification::query()->count())->toBe($before)
        ->and(friendNotifRequestRows($this->ana, $request->id))->toHaveCount(1);
});

it('keeps the request notification when the cancel or decline rolls back after the delete', function (string $how) {
    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertCreated();
    $request = FriendRequest::query()->sole();
    $thrown = false;
    DB::listen(function (QueryExecuted $query) use (&$thrown): void {
        if (! $thrown && str_starts_with($query->sql, 'delete from `notifications`')) {
            $thrown = true;
            throw new RuntimeException('boom');
        }
    });

    $graph = app(FriendGraph::class);
    expect(fn () => $how === 'cancel' ? $graph->cancel($this->me, $request->id) : $graph->decline($this->ana, $request->id))
        ->toThrow(RuntimeException::class, 'boom');

    expect($thrown)->toBeTrue()
        ->and(FriendRequest::query()->find($request->id))->not->toBeNull()
        ->and(friendNotifRequestRows($this->ana, $request->id))->toHaveCount(1);
})->with(['cancel', 'decline']);

it('keeps the receiver\'s Invite through 60 send and cancel cycles from one sender', function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-12-01 09:00:00'));
    $invite = app(Notifier::class)->send($this->ana, NotificationType::Invite, ['invite_id' => 1, 'challenger_id' => $this->me->id, 'outcome' => null]);
    Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00'));

    $graph = app(FriendGraph::class);
    for ($i = 0; $i < 60; $i++) {
        $request = $graph->send($this->me, null, $this->ana->id)['request'];
        expect($graph->cancel($this->me, $request->id))->toBeTrue();
    }

    $rows = friendNotifRows($this->ana);
    expect(array_map(fn (Notification $n) => $n->id, $rows))->toBe([$invite->id])
        ->and(Notification::query()->where('type', NotificationType::FriendRequest)->count())->toBeLessThanOrEqual(1);
});

it('broadcasts nothing for a deleted request notification', function () {
    Queue::fake();
    $bo = User::factory()->create(['name' => 'Bo Striker', 'email' => 'bo@example.com']);
    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertCreated();
    $this->actingAs($bo)->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertCreated();
    Queue::assertPushed(BroadcastEvent::class, 2);
    $mine = FriendRequest::query()->where('sender_id', $this->me->id)->sole();
    $bos = FriendRequest::query()->where('sender_id', $bo->id)->sole();

    $this->actingAs($this->me)->deleteJson("/api/friends/requests/{$mine->id}")->assertNoContent();
    $this->actingAs($this->ana)->postJson("/api/friends/requests/{$bos->id}/decline")->assertOk();

    Queue::assertPushed(BroadcastEvent::class, 2);
    expect(Notification::query()->count())->toBe(0);
});

// An account delete (App\Accounts\AccountDeleter) removes the pending requests the player sent, so it removes the
// receivers' notifications for them the same way a cancel does.

it('deletes the receiver\'s notification of a pending request when its sender\'s account is deleted or purged', function (string $how) {
    Queue::fake();
    $graph = app(FriendGraph::class);
    $bo = User::factory()->create(['name' => 'Bo Striker', 'email' => 'bo@example.com']);
    $graph->send($bo, null, $this->ana->id);
    $request = $graph->send($this->me, null, $this->ana->id)['request'];
    app(Notifier::class)->send($this->ana, NotificationType::Invite, ['invite_id' => 1, 'challenger_id' => $bo->id, 'outcome' => null]);
    app(Notifier::class)->send($this->ana, NotificationType::Test);
    expect(friendNotifRequestRows($this->ana, $request->id))->toHaveCount(1);
    $pushed = Queue::pushed(BroadcastEvent::class)->count();

    $how === 'delete' ? app(AccountDeleter::class)->delete($this->me) : app(AccountDeleter::class)->purge([$this->me->id]);

    expect(FriendRequest::query()->find($request->id))->toBeNull()
        ->and(friendNotifRequestRows($this->ana, $request->id))->toBe([])
        ->and(array_map(fn (Notification $n) => $n->type->value, friendNotifRows($this->ana)))
        ->toEqualCanonicalizing(['friend_request', 'invite', 'test'])
        ->and(Queue::pushed(BroadcastEvent::class)->count())->toBe($pushed);
})->with(['delete', 'purge']);

it('leaves no notification rows of an account deleted or purged that received a request', function (string $how) {
    $graph = app(FriendGraph::class);
    $graph->send($this->ana, null, $this->me->id);
    expect(friendNotifRows($this->me))->toHaveCount(1);

    $how === 'delete' ? app(AccountDeleter::class)->delete($this->me) : app(AccountDeleter::class)->purge([$this->me->id]);

    expect(Notification::query()->count())->toBe(0)
        ->and(FriendRequest::query()->count())->toBe(0);
})->with(['delete', 'purge']);

it('keeps the accepted notification of another player when the accepter\'s account is deleted', function () {
    $request = app(FriendGraph::class)->send($this->ana, null, $this->me->id)['request'];
    app(FriendGraph::class)->accept($this->me, $request->id);

    app(AccountDeleter::class)->delete($this->me);

    $rows = friendNotifRows($this->ana);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->type)->toBe(NotificationType::FriendAccepted)
        ->and($rows[0]->payload()['text'])->toBe('Deleted player accepted your friend request.');
});

it('deletes the request notifications of every receiver when a player with several pending requests is purged', function () {
    $bo = User::factory()->create(['name' => 'Bo Striker', 'email' => 'bo@example.com']);
    $graph = app(FriendGraph::class);
    $graph->send($this->me, null, $this->ana->id);
    $graph->send($this->me, null, $bo->id);
    $graph->send($bo, null, $this->ana->id);

    app(AccountDeleter::class)->purge([$this->me->id]);

    expect(array_map(fn (Notification $n) => $n->data['user_id'], friendNotifRows($this->ana)))->toBe([$bo->id])
        ->and(friendNotifRows($bo))->toBe([]);
});
