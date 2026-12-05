<?php

use App\Accounts\AccountDeleter;
use App\Enums\NotificationType;
use App\Events\Realtime\FriendsChanged;
use App\Events\Realtime\NotificationCreated;
use App\Events\Realtime\NotificationsDeleted;
use App\Events\Realtime\NotificationUpdated;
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

/**
 * The events of that class queued for broadcast, in the order they were pushed (needs Queue::fake()).
 *
 * @template T of object
 *
 * @param  class-string<T>  $class
 * @return list<T>
 */
function friendNotifEvents(string $class): array
{
    return Queue::pushed(BroadcastEvent::class, fn (BroadcastEvent $job) => $job->event instanceof $class)
        ->map(fn (BroadcastEvent $job) => $job->event)->values()->all();
}

/** The one NotificationCreated broadcast the fake queue holds. */
function friendNotifBroadcast(): NotificationCreated
{
    $events = friendNotifEvents(NotificationCreated::class);
    expect($events)->toHaveCount(1);

    return $events[0];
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
    expect(array_keys($item))->toBe(['id', 'type', 'text', 'data', 'actions', 'link', 'created_at', 'read_at'])
        ->and($item['type'])->toBe('friend_request')
        ->and($item['text'])->toBe('Sam Keeper sent you a friend request.')
        ->and($item['data'])->toBe(['request_id' => $request->id, 'user_id' => $this->me->id])
        ->and(array_keys($item['data']))->toBe(['request_id', 'user_id'])
        ->and($item['actions'])->toBe(['accept', 'decline'])
        ->and($item['link'])->toBe('/friends?tab=requests')
        ->and($item['read_at'])->toBeNull()
        ->and(friendNotifKeys($item))->not->toContain('email');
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

/**
 * The list item of the player's one FriendRequest notification, as the player reads it.
 *
 * @return array<string, mixed>
 */
function friendNotifRequestItem(User $user): array
{
    $items = array_values(array_filter(
        test()->actingAs($user)->getJson('/api/notifications')->assertOk()->json('data'),
        fn (array $item) => $item['type'] === 'friend_request',
    ));
    expect($items)->toHaveCount(1);

    return $items[0];
}

/** Sam's request to Ana through the API, so Ana has its notification. */
function friendNotifSend(): FriendRequest
{
    test()->actingAs(test()->me)->postJson('/api/friends/requests', ['user_id' => test()->ana->id])->assertCreated();

    return FriendRequest::query()->where('sender_id', test()->me->id)->sole();
}

it('closes the receiver\'s request notification as accepted when they accept, and notifies the sender once', function () {
    $request = friendNotifSend();

    $this->actingAs($this->ana)->postJson("/api/friends/requests/{$request->id}/accept")->assertOk();

    $mine = friendNotifRows($this->me);
    expect($mine)->toHaveCount(1)
        ->and($mine[0]->type)->toBe(NotificationType::FriendAccepted)
        ->and(friendNotifRows($this->ana))->toHaveCount(1);

    $item = friendNotifRequestItem($this->ana);
    expect($item['data'])->toEqual(['request_id' => $request->id, 'user_id' => $this->me->id, 'outcome' => 'accepted'])
        ->and($item['text'])->toBe('Sam Keeper sent you a friend request. Accepted.')
        ->and($item['actions'])->toBe([])
        ->and($item['link'])->toBe('/friends?tab=requests');
});

it('closes the request notification of a request a send accepts, and notifies the original sender once', function () {
    $this->actingAs($this->ana)->postJson('/api/friends/requests', ['user_id' => $this->me->id])->assertCreated();
    $theirs = FriendRequest::query()->sole();

    $this->actingAs($this->me)->postJson('/api/friends/requests', ['user_id' => $this->ana->id])
        ->assertOk()
        ->assertJsonPath('request.status', 'accepted');

    $rows = friendNotifRows($this->ana);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->type)->toBe(NotificationType::FriendAccepted)
        ->and(friendNotifRows($this->me))->toHaveCount(1);

    $item = friendNotifRequestItem($this->me);
    expect($item['data'])->toEqual(['request_id' => $theirs->id, 'user_id' => $this->ana->id, 'outcome' => 'accepted'])
        ->and($item['text'])->toBe('Ana Winger sent you a friend request. Accepted.')
        ->and($item['actions'])->toBe([]);
});

it('closes the receiver\'s request notification as declined, keeps their other rows and tells the sender nothing', function () {
    $request = friendNotifSend();
    friendNotifOtherRows($this->ana);
    $mine = 'friend_request '.json_encode(friendNotifRequestRows($this->ana, $request->id)[0]->data);
    $others = array_values(array_diff(friendNotifSummary($this->ana), [$mine]));
    Queue::fake();

    $this->actingAs($this->ana)->postJson("/api/friends/requests/{$request->id}/decline")->assertOk();

    $row = friendNotifRequestRows($this->ana, $request->id)[0];
    expect($row->data['outcome'])->toBe('declined')
        ->and($row->payload()['text'])->toBe('Sam Keeper sent you a friend request. Declined.')
        ->and($row->payload()['actions'])->toBe([])
        ->and($row->read_at)->toBeNull()
        ->and(array_values(array_diff(friendNotifSummary($this->ana), ['friend_request '.json_encode($row->data)])))->toBe($others)
        ->and($others)->toHaveCount(3)
        ->and(friendNotifRows($this->me))->toBe([])
        ->and(friendNotifEvents(NotificationCreated::class))->toBe([])
        ->and(friendNotifEvents(NotificationsDeleted::class))->toBe([])
        ->and(friendNotifEvents(NotificationUpdated::class))->toHaveCount(1);
});

it('keeps the receiver\'s request notification as cancelled when the sender cancels, and updates it live', function () {
    $request = friendNotifSend();
    friendNotifOtherRows($this->ana);
    $before = friendNotifRequestRows($this->ana, $request->id)[0];
    $others = array_values(array_diff(friendNotifSummary($this->ana), ['friend_request '.json_encode($before->data)]));
    Queue::fake();

    $this->actingAs($this->me)->deleteJson("/api/friends/requests/{$request->id}")->assertNoContent();

    $row = friendNotifRequestRows($this->ana, $request->id)[0];
    expect($row->id)->toBe($before->id)
        ->and($row->data['outcome'])->toBe('cancelled')
        ->and($row->read_at)->toBeNull()
        ->and(array_values(array_diff(friendNotifSummary($this->ana), ['friend_request '.json_encode($row->data)])))->toBe($others)
        ->and($others)->toHaveCount(3)
        ->and(friendNotifEvents(NotificationCreated::class))->toBe([])
        ->and(friendNotifEvents(NotificationsDeleted::class))->toBe([]);

    $updated = friendNotifEvents(NotificationUpdated::class);
    expect($updated)->toHaveCount(1)
        ->and($updated[0]->broadcastOn())->toEqual([new PrivateChannel('users.'.$this->ana->id)])
        ->and(array_keys($updated[0]->broadcastWith()))
        ->toBe(['id', 'type', 'text', 'data', 'actions', 'link', 'created_at', 'read_at'])
        ->and($updated[0]->broadcastWith()['text'])->toBe('Sam Keeper sent you a friend request. Request cancelled.')
        ->and($updated[0]->broadcastWith()['actions'])->toBe([])
        ->and(friendNotifKeys($updated[0]->broadcastWith()))->not->toContain('email')
        ->and(json_encode($updated[0]->broadcastWith()))->not->toContain('@example.com');
});

it('changes no row on a 404 for a player who is not the receiver, a cancel or an unknown id', function () {
    $request = friendNotifSend();
    $bo = User::factory()->create(['name' => 'Bo Striker', 'email' => 'bo@example.com']);
    $before = friendNotifSummary($this->ana);
    Queue::fake();
    $body = ['message' => 'Request not found.'];

    // The sender and a third player can't answer, the receiver can't cancel, and an unknown id is no request.
    foreach ([$this->me, $bo] as $player) {
        $this->actingAs($player)->postJson("/api/friends/requests/{$request->id}/accept")->assertNotFound()->assertExactJson($body);
        $this->actingAs($player)->postJson("/api/friends/requests/{$request->id}/decline")->assertNotFound()->assertExactJson($body);
    }
    $this->actingAs($this->me)->postJson('/api/friends/requests/999999/accept')->assertNotFound()->assertExactJson($body);
    $this->actingAs($this->me)->deleteJson('/api/friends/requests/999999')->assertNotFound()->assertExactJson($body);
    $this->actingAs($this->ana)->deleteJson("/api/friends/requests/{$request->id}")->assertNotFound()->assertExactJson($body);

    expect(Notification::query()->count())->toBe(1)
        ->and(friendNotifSummary($this->ana))->toBe($before)
        ->and(friendNotifRequestRows($this->ana, $request->id)[0]->payload()['actions'])->toBe(['accept', 'decline']);
    Queue::assertNotPushed(BroadcastEvent::class);
});

it('closes the caller\'s open notification of a request that is gone as no longer pending, on the 404', function (string $answer) {
    // A row from before outcomes were stored: its request was answered and deleted, the row never closed.
    $notifier = app(Notifier::class);
    $row = $notifier->send($this->ana, NotificationType::FriendRequest, ['request_id' => 4711, 'user_id' => $this->me->id]);
    $other = $notifier->send($this->me, NotificationType::FriendRequest, ['request_id' => 4711, 'user_id' => $this->ana->id]);
    $later = $notifier->send($this->ana, NotificationType::FriendRequest, ['request_id' => 4712, 'user_id' => $this->me->id]);
    $row->markAsRead();
    $readAt = $row->refresh()->read_at;
    Queue::fake();

    $this->actingAs($this->ana)->postJson("/api/friends/requests/4711/{$answer}")
        ->assertNotFound()
        ->assertExactJson(['message' => 'Request not found.']);

    $row->refresh();
    expect($row->data['outcome'])->toBe('gone')
        ->and($row->read_at)->toEqual($readAt)
        ->and($row->payload()['text'])->toBe('Sam Keeper sent you a friend request. No longer pending.')
        ->and($row->payload()['actions'])->toBe([])
        ->and($other->refresh()->data)->not->toHaveKey('outcome')
        ->and($later->refresh()->data)->not->toHaveKey('outcome');

    $updated = friendNotifEvents(NotificationUpdated::class);
    expect($updated)->toHaveCount(1)
        ->and($updated[0]->broadcastOn())->toEqual([new PrivateChannel('users.'.$this->ana->id)])
        ->and($updated[0]->broadcastWith()['id'])->toBe($row->id)
        ->and(friendNotifEvents(FriendsChanged::class))->toBe([]);
})->with(['accept', 'decline']);

it('keeps the outcome of an answered or cancelled request on a later 404', function (string $how, string $outcome) {
    $request = friendNotifSend();
    match ($how) {
        'accept' => $this->actingAs($this->ana)->postJson("/api/friends/requests/{$request->id}/accept")->assertOk(),
        'decline' => $this->actingAs($this->ana)->postJson("/api/friends/requests/{$request->id}/decline")->assertOk(),
        'cancel' => $this->actingAs($this->me)->deleteJson("/api/friends/requests/{$request->id}")->assertNoContent(),
    };
    Queue::fake();

    foreach (['accept', 'decline'] as $answer) {
        $this->actingAs($this->ana)->postJson("/api/friends/requests/{$request->id}/{$answer}")
            ->assertNotFound()
            ->assertExactJson(['message' => 'Request not found.']);
    }

    expect(friendNotifRequestRows($this->ana, $request->id)[0]->data['outcome'])->toBe($outcome)
        ->and(friendNotifRequestItem($this->ana)['actions'])->toBe([]);
    Queue::assertNotPushed(BroadcastEvent::class);
})->with([
    ['accept', 'accepted'],
    ['decline', 'declined'],
    ['cancel', 'cancelled'],
]);

it('leaves the request notification open when the cancel or decline rolls back after closing it', function (string $how) {
    $request = friendNotifSend();
    Queue::fake();
    $thrown = false;
    DB::listen(function (QueryExecuted $query) use (&$thrown): void {
        if (! $thrown && str_starts_with($query->sql, 'update `notifications`')) {
            $thrown = true;
            throw new RuntimeException('boom');
        }
    });

    $graph = app(FriendGraph::class);
    expect(fn () => $how === 'cancel' ? $graph->cancel($this->me, $request->id) : $graph->decline($this->ana, $request->id))
        ->toThrow(RuntimeException::class, 'boom');

    expect($thrown)->toBeTrue()
        ->and(FriendRequest::query()->find($request->id))->not->toBeNull()
        ->and(friendNotifRequestRows($this->ana, $request->id))->toHaveCount(1)
        ->and(friendNotifRequestRows($this->ana, $request->id)[0]->data)->not->toHaveKey('outcome');
    Queue::assertNotPushed(BroadcastEvent::class);
})->with(['cancel', 'decline']);

it('replaces the receiver\'s earlier request notifications of a sender on a new send, and tells their tabs', function (string $how) {
    $request = friendNotifSend();
    $how === 'cancel'
        ? $this->actingAs($this->me)->deleteJson("/api/friends/requests/{$request->id}")->assertNoContent()
        : $this->actingAs($this->ana)->postJson("/api/friends/requests/{$request->id}/decline")->assertOk();
    $old = friendNotifRequestRows($this->ana, $request->id)[0];
    $bo = friendNotifOtherRows($this->ana);
    // A notification of another type from the same sender stays.
    $accepted = app(Notifier::class)->send($this->ana, NotificationType::FriendAccepted, ['request_id' => 1, 'user_id' => $this->me->id]);
    Queue::fake();

    $again = friendNotifSend();

    $requests = array_values(array_filter(friendNotifRows($this->ana), fn (Notification $n) => $n->type === NotificationType::FriendRequest));
    expect(array_map(fn (Notification $n) => $n->data['user_id'], $requests))->toEqualCanonicalizing([$this->me->id, $bo->id])
        ->and(Notification::query()->find($old->id))->toBeNull()
        ->and(Notification::query()->find($accepted->id))->not->toBeNull()
        ->and(friendNotifRequestRows($this->ana, $again->id))->toHaveCount(1)
        ->and(friendNotifRows($this->ana))->toHaveCount(5);

    $deleted = friendNotifEvents(NotificationsDeleted::class);
    expect($deleted)->toHaveCount(1)
        ->and($deleted[0]->broadcastOn())->toEqual([new PrivateChannel('users.'.$this->ana->id)])
        ->and($deleted[0]->broadcastWith()['ids'])->toBe([$old->id])
        ->and(friendNotifBroadcast()->broadcastWith()['actions'])->toBe(['accept', 'decline']);
})->with(['cancel', 'decline']);

it('keeps the sender\'s earlier request notification on a refused send', function () {
    $request = friendNotifSend();
    $before = friendNotifSummary($this->ana);
    Queue::fake();

    $this->actingAs($this->me)->postJson('/api/friends/requests', ['user_id' => $this->ana->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['player' => FriendGraph::PENDING]);

    expect(friendNotifSummary($this->ana))->toBe($before)
        ->and(friendNotifRequestRows($this->ana, $request->id))->toHaveCount(1);
    Queue::assertNotPushed(BroadcastEvent::class);
});

it('keeps at most one request notification and the open Invite through 60 send and cancel cycles', function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-12-01 09:00:00'));
    $invite = app(Notifier::class)->send($this->ana, NotificationType::Invite, ['invite_id' => 1, 'challenger_id' => $this->me->id, 'outcome' => null]);
    Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00'));

    $graph = app(FriendGraph::class);
    for ($i = 0; $i < 60; $i++) {
        $request = $graph->send($this->me, null, $this->ana->id)['request'];
        expect($graph->cancel($this->me, $request->id))->toBeTrue();
    }

    expect(friendNotifRows($this->ana))->toHaveCount(2)
        ->and(Notification::query()->where('type', NotificationType::FriendRequest)->count())->toBe(1);

    $data = $this->actingAs($this->ana)->getJson('/api/notifications')->assertOk()->json('data');
    expect(array_column($data, 'id'))->toContain($invite->id)
        ->and(collect($data)->firstWhere('id', $invite->id)['actions'])->toBe(['accept', 'decline']);
});

it('creates and deletes no notification on a cancel or decline, and updates the receiver\'s rows live', function () {
    Queue::fake();
    $bo = User::factory()->create(['name' => 'Bo Striker', 'email' => 'bo@example.com']);
    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertCreated();
    $this->actingAs($bo)->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertCreated();
    $mine = FriendRequest::query()->where('sender_id', $this->me->id)->sole();
    $bos = FriendRequest::query()->where('sender_id', $bo->id)->sole();

    $this->actingAs($this->me)->deleteJson("/api/friends/requests/{$mine->id}")->assertNoContent();
    $this->actingAs($this->ana)->postJson("/api/friends/requests/{$bos->id}/decline")->assertOk();

    expect(friendNotifEvents(NotificationCreated::class))->toHaveCount(2)
        ->and(friendNotifEvents(NotificationsDeleted::class))->toBe([])
        ->and(array_map(fn (NotificationUpdated $e) => $e->userId, friendNotifEvents(NotificationUpdated::class)))
        ->toBe([$this->ana->id, $this->ana->id])
        ->and(Notification::query()->count())->toBe(2);
});

it('leaves the friend request pending when the receiver deletes its notification', function () {
    $request = friendNotifSend();
    $row = friendNotifRequestRows($this->ana, $request->id)[0];

    $this->actingAs($this->ana)->deleteJson("/api/notifications/{$row->id}")->assertNoContent();

    expect(Notification::query()->count())->toBe(0)
        ->and(FriendRequest::query()->find($request->id))->not->toBeNull();
    $this->getJson('/api/friends/requests/count')->assertOk()->assertExactJson(['incoming' => 1]);
    $this->getJson('/api/friends/requests')->assertOk()->assertJsonPath('incoming.0.id', $request->id);
});

// An account delete (App\Accounts\AccountDeleter) removes the pending requests the player sent and the receivers'
// notifications for them (Notifier::forget()).

it('deletes the receiver\'s notification of a pending request when its sender\'s account is deleted or purged', function (string $how) {
    Queue::fake();
    $graph = app(FriendGraph::class);
    $bo = User::factory()->create(['name' => 'Bo Striker', 'email' => 'bo@example.com']);
    $graph->send($bo, null, $this->ana->id);
    $request = $graph->send($this->me, null, $this->ana->id)['request'];
    app(Notifier::class)->send($this->ana, NotificationType::Invite, ['invite_id' => 1, 'challenger_id' => $bo->id, 'outcome' => null]);
    app(Notifier::class)->send($this->ana, NotificationType::Test);
    expect(friendNotifRequestRows($this->ana, $request->id))->toHaveCount(1);
    $row = friendNotifRequestRows($this->ana, $request->id)[0];
    $pushed = Queue::pushed(BroadcastEvent::class)->count();

    $how === 'delete' ? app(AccountDeleter::class)->delete($this->me) : app(AccountDeleter::class)->purge([$this->me->id]);

    expect(FriendRequest::query()->find($request->id))->toBeNull()
        ->and(friendNotifRequestRows($this->ana, $request->id))->toBe([])
        ->and(array_map(fn (Notification $n) => $n->type->value, friendNotifRows($this->ana)))
        ->toEqualCanonicalizing(['friend_request', 'invite', 'test']);

    // The only broadcast of the delete is the receiver's deleted row: no friends.changed.
    $after = Queue::pushed(BroadcastEvent::class)->slice($pushed)->map(fn (BroadcastEvent $job) => $job->event)->values();
    expect($after)->toHaveCount(1)
        ->and($after[0])->toBeInstanceOf(NotificationsDeleted::class)
        ->and($after[0]->userId)->toBe($this->ana->id)
        ->and($after[0]->broadcastWith()['ids'])->toBe([$row->id]);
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
