<?php

use App\Models\FriendRequest;
use App\Models\Friendship;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

beforeEach(function () {
    // Sanctum treats requests from local-footy-knowledge.com as the SPA (session + CSRF).
    $this->withHeader('Referer', 'https://local-footy-knowledge.com');

    $this->me = User::factory()->create(['name' => 'Sam Keeper', 'email' => 'sam@example.com']);
    $this->ana = User::factory()->create(['name' => 'Ana Winger', 'email' => 'ana@example.com']);
    $this->bo = User::factory()->create(['name' => 'Bo Striker', 'email' => 'bo@example.com']);
    $this->actingAs($this->me);
});

function friendsRespondBefriend(User $a, User $b): void
{
    [$one, $two] = Friendship::pair($a->id, $b->id);
    Friendship::query()->create(['user_one_id' => $one, 'user_two_id' => $two]);
}

function friendsRespondRequest(User $from, User $to): FriendRequest
{
    return FriendRequest::query()->create(['sender_id' => $from->id, 'receiver_id' => $to->id]);
}

function friendsRespondAreFriends(User $a, User $b): bool
{
    [$one, $two] = Friendship::pair($a->id, $b->id);

    return Friendship::query()->where('user_one_id', $one)->where('user_two_id', $two)->exists();
}

function friendsRespondCount(): int
{
    return test()->getJson('/api/friends/requests/count')->assertOk()->json('incoming');
}

// Accept and decline

it('accepts a request: the two become friends, the request is gone and the count drops', function () {
    $request = friendsRespondRequest($this->ana, $this->me);
    friendsRespondRequest($this->bo, $this->me);
    expect(friendsRespondCount())->toBe(2);

    $response = $this->postJson("/api/friends/requests/{$request->id}/accept")->assertOk();

    expect($response->json('request.id'))->toBe($request->id)
        ->and($response->json('request.status'))->toBe('accepted')
        ->and($response->json('request.direction'))->toBe('incoming')
        ->and($response->json('request.user'))->toBe(['id' => $this->ana->id, 'name' => 'Ana Winger'])
        ->and(friendsRespondAreFriends($this->me, $this->ana))->toBeTrue()
        ->and(FriendRequest::query()->find($request->id))->toBeNull()
        ->and(friendsRespondCount())->toBe(1)
        ->and(array_column($this->getJson('/api/friends')->json('friends'), 'id'))->toBe([$this->ana->id]);

    $this->actingAs($this->ana);
    expect(array_column($this->getJson('/api/friends')->json('friends'), 'id'))->toBe([$this->me->id]);
});

it('declines a request: no friendship, the request is gone and the count drops', function () {
    $request = friendsRespondRequest($this->ana, $this->me);
    expect(friendsRespondCount())->toBe(1);

    $response = $this->postJson("/api/friends/requests/{$request->id}/decline")->assertOk();

    expect($response->json('request.id'))->toBe($request->id)
        ->and($response->json('request.status'))->toBe('declined')
        ->and($response->json('request.direction'))->toBe('incoming')
        ->and($response->json('request.user'))->toBe(['id' => $this->ana->id, 'name' => 'Ana Winger'])
        ->and(Friendship::query()->count())->toBe(0)
        ->and(FriendRequest::query()->count())->toBe(0)
        ->and(friendsRespondCount())->toBe(0);
});

it('answers 404 with one body when the request is not the caller\'s to answer, unknown or already handled', function (string $action) {
    $mine = friendsRespondRequest($this->ana, $this->me);
    $sentByMe = friendsRespondRequest($this->me, $this->bo);
    $between = friendsRespondRequest($this->ana, $this->bo);
    $accepted = friendsRespondRequest(User::factory()->create(), $this->me);
    $this->postJson("/api/friends/requests/{$accepted->id}/accept")->assertOk();
    $declined = friendsRespondRequest($this->bo, $this->ana);
    $this->actingAs($this->ana);
    $this->postJson("/api/friends/requests/{$declined->id}/decline")->assertOk();
    $this->actingAs($this->me);

    $bodies = [];
    foreach ([$sentByMe->id, $between->id, $mine->id + 1000, $accepted->id, $declined->id] as $id) {
        $bodies[] = $this->postJson("/api/friends/requests/{$id}/{$action}")->assertNotFound()->getContent();
    }

    expect(array_unique($bodies))->toBe([$bodies[0]])
        ->and(json_decode($bodies[0], true))->toBe(['message' => 'Request not found.'])
        ->and(FriendRequest::query()->whereKey([$mine->id, $sentByMe->id, $between->id])->count())->toBe(3)
        ->and(Friendship::query()->count())->toBe(1);
})->with(['accept', 'decline']);

it('answers 404 to the sender of the request, the same body as an unknown id', function (string $action) {
    $request = friendsRespondRequest($this->me, $this->ana);

    $own = $this->postJson("/api/friends/requests/{$request->id}/{$action}")->assertNotFound();
    $unknown = $this->postJson('/api/friends/requests/999999/'.$action)->assertNotFound();

    expect($own->getContent())->toBe($unknown->getContent())
        ->and(FriendRequest::query()->whereKey($request->id)->exists())->toBeTrue();
})->with(['accept', 'decline']);

// Cancel

it('cancels an outgoing request', function () {
    $request = friendsRespondRequest($this->me, $this->ana);

    $response = $this->deleteJson("/api/friends/requests/{$request->id}")->assertNoContent();

    expect($response->getContent())->toBe('')
        ->and(FriendRequest::query()->count())->toBe(0)
        ->and($this->getJson('/api/friends/requests')->json('outgoing'))->toBe([]);

    $this->actingAs($this->ana);
    expect(friendsRespondCount())->toBe(0);
});

it('refuses to cancel a request of someone else and changes nothing', function () {
    $incoming = friendsRespondRequest($this->ana, $this->me);
    $between = friendsRespondRequest($this->ana, $this->bo);

    $bodies = [];
    foreach ([$incoming->id, $between->id, $between->id + 1000] as $id) {
        $bodies[] = $this->deleteJson("/api/friends/requests/{$id}")->assertNotFound()->getContent();
    }

    expect(array_unique($bodies))->toBe([$bodies[0]])
        ->and(json_decode($bodies[0], true))->toBe(['message' => 'Request not found.'])
        ->and(FriendRequest::query()->count())->toBe(2);
});

// Remove

it('removes a friend for both players, from either side', function (string $side) {
    $side === 'lower' ? friendsRespondBefriend($this->me, $this->ana) : friendsRespondBefriend($this->ana, $this->me);
    friendsRespondBefriend($this->me, $this->bo);
    friendsRespondBefriend($this->ana, $this->bo);

    $response = $this->deleteJson("/api/friends/{$this->ana->id}")->assertNoContent();

    expect($response->getContent())->toBe('')
        ->and(friendsRespondAreFriends($this->me, $this->ana))->toBeFalse()
        ->and(array_column($this->getJson('/api/friends')->json('friends'), 'id'))->toBe([$this->bo->id]);

    $this->actingAs($this->ana);
    expect(array_column($this->getJson('/api/friends')->json('friends'), 'id'))->toBe([$this->bo->id]);
})->with(['lower', 'higher']);

it('answers 404 when removing a player who is no friend or does not exist', function () {
    friendsRespondBefriend($this->ana, $this->bo);

    $notFriend = $this->deleteJson("/api/friends/{$this->ana->id}")->assertNotFound();
    $unknown = $this->deleteJson('/api/friends/999999')->assertNotFound();
    $self = $this->deleteJson("/api/friends/{$this->me->id}")->assertNotFound();

    expect($notFriend->json())->toBe(['message' => 'Not a friend.'])
        ->and($unknown->getContent())->toBe($notFriend->getContent())
        ->and($self->getContent())->toBe($notFriend->getContent())
        ->and(Friendship::query()->count())->toBe(1);
});

// Guests

it('answers 401 to guests on every friends endpoint', function (string $method, string $uri) {
    $request = friendsRespondRequest($this->ana, $this->me);
    friendsRespondBefriend($this->me, $this->bo);
    Auth::guard('web')->forgetUser();
    app('auth')->forgetGuards();

    $this->json($method, str_replace(['{id}', '{user}'], [(string) $request->id, (string) $this->bo->id], $uri))
        ->assertUnauthorized();

    expect(FriendRequest::query()->count())->toBe(1)
        ->and(Friendship::query()->count())->toBe(1);
})->with([
    ['GET', '/api/friends'],
    ['DELETE', '/api/friends/{user}'],
    ['GET', '/api/friends/{user}/stats'],
    ['GET', '/api/friends/requests'],
    ['GET', '/api/friends/requests/count'],
    ['POST', '/api/friends/requests'],
    ['POST', '/api/friends/requests/{id}/accept'],
    ['POST', '/api/friends/requests/{id}/decline'],
    ['DELETE', '/api/friends/requests/{id}'],
]);
