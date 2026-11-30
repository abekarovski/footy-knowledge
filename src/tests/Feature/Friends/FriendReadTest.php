<?php

use App\Models\FriendRequest;
use App\Models\Friendship;
use App\Models\User;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    // Sanctum treats requests from local-footy-knowledge.com as the SPA (session + CSRF).
    $this->withHeader('Referer', 'https://local-footy-knowledge.com');

    $this->me = User::factory()->create(['name' => 'Sam Keeper', 'email' => 'sam@example.com']);
    $this->ana = User::factory()->create(['name' => 'Ana Winger', 'email' => 'ana@example.com']);
    $this->bo = User::factory()->create(['name' => 'Bo Striker', 'email' => 'bo@example.com']);
    $this->cy = User::factory()->create(['name' => 'Cy Sweeper', 'email' => 'cy@example.com']);
    $this->di = User::factory()->create(['name' => 'Di Libero', 'email' => 'di@example.com']);
    $this->actingAs($this->me);
});

function friendsReadBefriend(User $a, User $b): void
{
    [$one, $two] = Friendship::pair($a->id, $b->id);
    Friendship::query()->create(['user_one_id' => $one, 'user_two_id' => $two]);
}

function friendsReadRequest(User $from, User $to): FriendRequest
{
    return FriendRequest::query()->create(['sender_id' => $from->id, 'receiver_id' => $to->id]);
}

/**
 * Every key at any depth of a JSON body.
 *
 * @return list<string|int>
 */
function friendsReadKeys(mixed $json): array
{
    if (! is_array($json)) {
        return [];
    }
    $keys = [];
    foreach ($json as $key => $value) {
        $keys[] = $key;
        array_push($keys, ...friendsReadKeys($value));
    }

    return $keys;
}

it('lists only the caller\'s friends, from either side of the pair, as id and name', function () {
    friendsReadBefriend($this->me, $this->bo);
    friendsReadBefriend($this->ana, $this->me);
    friendsReadBefriend($this->cy, $this->di);

    $response = $this->getJson('/api/friends')->assertOk();

    expect($response->json())->toBe(['friends' => [
        ['id' => $this->ana->id, 'name' => 'Ana Winger'],
        ['id' => $this->bo->id, 'name' => 'Bo Striker'],
    ]]);
});

it('lists no friends for a player without any', function () {
    $this->getJson('/api/friends')->assertOk()->assertExactJson(['friends' => []]);
});

it('lists the pending incoming and outgoing requests with the other player', function () {
    $in = friendsReadRequest($this->ana, $this->me);
    $out = friendsReadRequest($this->me, $this->bo);
    friendsReadRequest($this->cy, $this->di);

    $response = $this->getJson('/api/friends/requests')->assertOk();

    expect(array_keys($response->json()))->toBe(['incoming', 'outgoing'])
        ->and($response->json('incoming'))->toHaveCount(1)
        ->and($response->json('outgoing'))->toHaveCount(1)
        ->and(array_keys($response->json('incoming.0')))->toBe(['id', 'status', 'direction', 'created_at', 'user'])
        ->and($response->json('incoming.0.id'))->toBe($in->id)
        ->and($response->json('incoming.0.status'))->toBe('pending')
        ->and($response->json('incoming.0.direction'))->toBe('incoming')
        ->and($response->json('incoming.0.created_at'))->toBe($in->created_at->toIso8601String())
        ->and($response->json('incoming.0.user'))->toBe(['id' => $this->ana->id, 'name' => 'Ana Winger'])
        ->and($response->json('outgoing.0.id'))->toBe($out->id)
        ->and($response->json('outgoing.0.status'))->toBe('pending')
        ->and($response->json('outgoing.0.direction'))->toBe('outgoing')
        ->and($response->json('outgoing.0.user'))->toBe(['id' => $this->bo->id, 'name' => 'Bo Striker']);
});

it('lists the requests newest first', function () {
    $this->travelTo(now()->subMinutes(5));
    $older = friendsReadRequest($this->ana, $this->me);
    $this->travelBack();
    $newer = friendsReadRequest($this->bo, $this->me);

    expect(array_column($this->getJson('/api/friends/requests')->json('incoming'), 'id'))->toBe([$newer->id, $older->id]);
});

it('leaves accepted, declined and cancelled requests out of the lists', function () {
    $accepted = friendsReadRequest($this->ana, $this->me);
    $declined = friendsReadRequest($this->bo, $this->me);
    $cancelled = friendsReadRequest($this->me, $this->cy);
    $pending = friendsReadRequest($this->me, $this->di);

    $this->postJson("/api/friends/requests/{$accepted->id}/accept")->assertOk();
    $this->postJson("/api/friends/requests/{$declined->id}/decline")->assertOk();
    $this->deleteJson("/api/friends/requests/{$cancelled->id}")->assertNoContent();

    $response = $this->getJson('/api/friends/requests')->assertOk();
    expect($response->json('incoming'))->toBe([])
        ->and(array_column($response->json('outgoing'), 'id'))->toBe([$pending->id]);
});

it('counts the pending requests addressed to the caller', function () {
    friendsReadRequest($this->ana, $this->me);
    friendsReadRequest($this->bo, $this->me);
    friendsReadRequest($this->me, $this->cy);
    friendsReadRequest($this->cy, $this->di);

    $this->getJson('/api/friends/requests/count')->assertOk()->assertExactJson(['incoming' => 2]);

    $this->actingAs($this->ana);
    $this->getJson('/api/friends/requests/count')->assertOk()->assertExactJson(['incoming' => 0]);
});

it('never shows an email in any friends or requests response', function () {
    friendsReadBefriend($this->me, $this->ana);
    friendsReadRequest($this->bo, $this->me);
    friendsReadRequest($this->me, $this->cy);
    $acceptable = friendsReadRequest($this->di, $this->me);
    $ed = User::factory()->create(['name' => 'Ed Back', 'email' => 'ed@example.com']);
    $fy = User::factory()->create(['name' => 'Fy Wide', 'email' => 'fy@example.com']);
    $gu = User::factory()->create(['name' => 'Gu Holder', 'email' => 'gu@example.com']);
    friendsReadRequest($fy, $this->me);
    $declinable = friendsReadRequest($gu, $this->me);

    /** @var list<TestResponse> $responses */
    $responses = [
        $this->getJson('/api/friends'),
        $this->getJson('/api/friends/requests'),
        $this->getJson('/api/friends/requests/count'),
        $this->postJson("/api/friends/requests/{$acceptable->id}/accept"),
        $this->postJson('/api/friends/requests', ['email' => 'ed@example.com']),
        $this->postJson('/api/friends/requests', ['user_id' => $fy->id]),
        $this->postJson("/api/friends/requests/{$declinable->id}/decline"),
    ];

    expect(array_map(fn (TestResponse $r) => $r->status(), $responses))->toBe([200, 200, 200, 200, 201, 200, 200]);
    foreach ($responses as $response) {
        expect(friendsReadKeys($response->json()))->not->toContain('email');
        foreach (['ana', 'bo', 'cy', 'di', 'ed', 'fy', 'gu', 'sam'] as $name) {
            expect($response->getContent())->not->toContain("{$name}@example.com");
        }
    }
});
