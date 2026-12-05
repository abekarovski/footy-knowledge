<?php

use App\Events\Realtime\FriendsChanged;
use App\Events\Realtime\UserEvent;
use App\Friends\FriendGraph;
use App\Models\FriendRequest;
use App\Models\Friendship;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    // Sanctum treats requests from local-footy-knowledge.com as the SPA (session + CSRF).
    $this->withHeader('Referer', 'https://local-footy-knowledge.com');

    $this->me = User::factory()->create(['name' => 'Sam Keeper', 'email' => 'sam@example.com']);
    $this->ana = User::factory()->create(['name' => 'Ana Winger', 'email' => 'ana@example.com']);
    $this->actingAs($this->me);
});

/**
 * The FriendsChanged events dispatched since Event::fake(), as [user id, payload], by user id.
 *
 * @return list<array{int, array<string, mixed>}>
 */
function friendEventsSent(): array
{
    return Event::dispatched(FriendsChanged::class)
        ->map(fn (array $arguments) => [$arguments[0]->userId, $arguments[0]->broadcastWith()])
        ->sortBy(fn (array $sent) => $sent[0])
        ->values()->all();
}

/**
 * One event for each of Sam and Ana with this payload, in the shape of friendEventsSent().
 *
 * @return list<array{int, array<string, mixed>}>
 */
function friendEventsBoth(string $change, ?int $requestId): array
{
    $payload = ['change' => $change, 'request_id' => $requestId];

    return [[test()->me->id, $payload], [test()->ana->id, $payload]];
}

function friendEventsRequest(User $from, User $to): FriendRequest
{
    return FriendRequest::query()->create(['sender_id' => $from->id, 'receiver_id' => $to->id]);
}

function friendEventsBefriend(User $a, User $b): void
{
    [$one, $two] = Friendship::pair($a->id, $b->id);
    Friendship::query()->create(['user_one_id' => $one, 'user_two_id' => $two]);
}

it('is a user event on the player\'s private channel with only the change and the request id', function (string $change, ?int $requestId) {
    $event = new FriendsChanged(7, $change, $requestId);

    expect($event)->toBeInstanceOf(UserEvent::class)
        ->and($event->broadcastOn())->toEqual([new PrivateChannel('users.7')])
        ->and($event->broadcastAs())->toBe('friends.changed')
        ->and($event->broadcastWith())->toBe(['change' => $change, 'request_id' => $requestId]);
})->with([
    ['sent', 31],
    ['accepted', 31],
    ['declined', 31],
    ['cancelled', 31],
    ['removed', null],
]);

it('tells both players about a new request', function () {
    Event::fake([FriendsChanged::class]);

    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertCreated();

    expect(friendEventsSent())->toBe(friendEventsBoth('sent', FriendRequest::query()->sole()->id));
});

it('tells both players about a send that accepts the other player\'s request', function () {
    $theirs = friendEventsRequest($this->ana, $this->me);
    Event::fake([FriendsChanged::class]);

    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertOk();

    expect(friendEventsSent())->toBe(friendEventsBoth('accepted', $theirs->id));
});

it('tells both players about an accept', function () {
    $request = friendEventsRequest($this->ana, $this->me);
    Event::fake([FriendsChanged::class]);

    $this->postJson("/api/friends/requests/{$request->id}/accept")->assertOk();

    expect(friendEventsSent())->toBe(friendEventsBoth('accepted', $request->id));
});

it('tells both players about a decline', function () {
    $request = friendEventsRequest($this->ana, $this->me);
    Event::fake([FriendsChanged::class]);

    $this->postJson("/api/friends/requests/{$request->id}/decline")->assertOk();

    expect(friendEventsSent())->toBe(friendEventsBoth('declined', $request->id));
});

it('tells both players about a cancel', function () {
    $request = friendEventsRequest($this->me, $this->ana);
    Event::fake([FriendsChanged::class]);

    $this->deleteJson("/api/friends/requests/{$request->id}")->assertNoContent();

    expect(friendEventsSent())->toBe(friendEventsBoth('cancelled', $request->id));
});

it('tells both players about a removed friend, without a request id', function () {
    friendEventsBefriend($this->me, $this->ana);
    Event::fake([FriendsChanged::class]);

    $this->deleteJson("/api/friends/{$this->ana->id}")->assertNoContent();

    expect(friendEventsSent())->toBe(friendEventsBoth('removed', null));
});

it('tells nobody about a refused send', function () {
    Event::fake([FriendsChanged::class]);

    $this->postJson('/api/friends/requests', ['email' => 'nobody@example.com'])->assertUnprocessable();
    $this->postJson('/api/friends/requests', ['user_id' => $this->me->id])->assertUnprocessable();
    $pending = friendEventsRequest($this->me, $this->ana);
    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertUnprocessable();
    $pending->delete();
    friendEventsBefriend($this->me, $this->ana);
    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertUnprocessable();

    Event::assertNotDispatched(FriendsChanged::class);
});

it('tells nobody about an accept, decline or cancel that is not found, or a remove of a non-friend', function () {
    $request = friendEventsRequest($this->me, $this->ana);
    Event::fake([FriendsChanged::class]);

    $this->postJson("/api/friends/requests/{$request->id}/accept")->assertNotFound();
    $this->postJson("/api/friends/requests/{$request->id}/decline")->assertNotFound();
    $this->actingAs($this->ana)->deleteJson("/api/friends/requests/{$request->id}")->assertNotFound();
    $this->postJson('/api/friends/requests/999999/accept')->assertNotFound();
    $this->deleteJson("/api/friends/{$this->me->id}")->assertNotFound();

    Event::assertNotDispatched(FriendsChanged::class);
});

it('queues the broadcast only when the surrounding transaction commits', function (bool $commits) {
    Queue::fake();
    $changed = fn () => Queue::pushed(BroadcastEvent::class, fn (BroadcastEvent $job) => $job->event instanceof FriendsChanged);
    $inside = null;

    try {
        DB::transaction(function () use ($commits, $changed, &$inside): void {
            app(FriendGraph::class)->send($this->me, null, $this->ana->id);
            $inside = $changed()->count();
            if (! $commits) {
                throw new RuntimeException('boom');
            }
        });
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('boom');
    }

    expect($inside)->toBe(0)
        ->and(FriendRequest::query()->count())->toBe($commits ? 1 : 0)
        ->and($changed())->toHaveCount($commits ? 2 : 0);
})->with(['committed' => true, 'rolled back' => false]);
