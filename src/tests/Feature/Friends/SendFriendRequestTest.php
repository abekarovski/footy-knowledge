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
    $this->actingAs($this->me);
});

/** Makes the two players friends, stored once with the lower id first. */
function friendsSendBefriend(User $a, User $b): void
{
    [$one, $two] = Friendship::pair($a->id, $b->id);
    Friendship::query()->create(['user_one_id' => $one, 'user_two_id' => $two]);
}

it('sends a request by email and answers 201 with the other player without an email', function () {
    $response = $this->postJson('/api/friends/requests', ['email' => 'ana@example.com'])->assertCreated();

    $request = FriendRequest::query()->sole();
    expect($request->sender_id)->toBe($this->me->id)
        ->and($request->receiver_id)->toBe($this->ana->id)
        ->and(array_keys($response->json()))->toBe(['request'])
        ->and(array_keys($response->json('request')))->toBe(['id', 'status', 'direction', 'created_at', 'user'])
        ->and($response->json('request.id'))->toBe($request->id)
        ->and($response->json('request.status'))->toBe('pending')
        ->and($response->json('request.direction'))->toBe('outgoing')
        ->and($response->json('request.user'))->toBe(['id' => $this->ana->id, 'name' => 'Ana Winger'])
        ->and($response->getContent())->not->toContain('ana@example.com');
});

it('sends a request by player id with the same shape', function () {
    $response = $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertCreated();

    expect(array_keys($response->json('request')))->toBe(['id', 'status', 'direction', 'created_at', 'user'])
        ->and($response->json('request.status'))->toBe('pending')
        ->and($response->json('request.direction'))->toBe('outgoing')
        ->and($response->json('request.user'))->toBe(['id' => $this->ana->id, 'name' => 'Ana Winger'])
        ->and(FriendRequest::query()->sole()->receiver_id)->toBe($this->ana->id);
});

it('matches the email trimmed and case-insensitive', function () {
    $this->postJson('/api/friends/requests', ['email' => ' Ana@Example.COM '])
        ->assertCreated()
        ->assertJsonPath('request.user.id', $this->ana->id);
});

it('refuses a body with both fields or neither', function (array $body) {
    $this->postJson('/api/friends/requests', $body)->assertUnprocessable();

    expect(FriendRequest::query()->count())->toBe(0);
})->with([
    'both' => [['email' => 'ana@example.com', 'user_id' => 2]],
    'neither' => [[]],
    'both null' => [['email' => null, 'user_id' => null]],
    'empty email' => [['email' => '']],
]);

it('refuses a player id that is not an integer', function (mixed $id) {
    $this->postJson('/api/friends/requests', ['user_id' => $id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('user_id');

    expect(FriendRequest::query()->count())->toBe(0);
})->with(['letters' => 'abc', 'a fraction' => 1.5, 'a boolean' => true, 'a list' => [[1]]]);

it('asks for an email or a player id when the form is empty', function (array $body) {
    $this->postJson('/api/friends/requests', $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'email' => 'Enter an email or player id.',
            'user_id' => 'Enter an email or player id.',
        ]);
})->with([
    'neither' => [[]],
    'both null' => [['email' => null, 'user_id' => null]],
    'empty email' => [['email' => '']],
    'blank email' => [['email' => '   ']],
]);

it('refuses a body with both fields in plain words', function () {
    $response = $this->postJson('/api/friends/requests', ['email' => 'ana@example.com', 'user_id' => $this->ana->id])
        ->assertUnprocessable();

    expect($response->json('errors'))->toBe(['email' => ['Send an email or a player id, not both.']]);
});

it('answers a player id that is no integer or too big for one like an unknown player', function (mixed $id) {
    $response = $this->postJson('/api/friends/requests', ['user_id' => $id])->assertUnprocessable();

    expect($response->json('errors'))->toBe(['user_id' => ['No player matches that email or id.']]);
})->with([
    'letters' => 'abc',
    'a fraction' => 1.5,
    'a boolean' => true,
    'a list' => [[1]],
    // What the page sends for 21 digits typed: Number() gives 1e+20.
    'a number past the integer range' => 1.0E+20,
    'a digit string past the integer range' => '123456789012345678901234567890',
]);

it('answers an email too long for any account like an unknown player', function () {
    $response = $this->postJson('/api/friends/requests', ['email' => str_repeat('a', 251).'@b.co'])->assertUnprocessable();

    expect($response->json('errors'))->toBe(['email' => ['No player matches that email or id.']]);
});

it('answers an unknown email and an unknown id with the same 422', function () {
    $byEmail = $this->postJson('/api/friends/requests', ['email' => 'nobody@example.com'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['player' => 'No player matches that email or id.']);
    $byId = $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id + 1000])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['player' => 'No player matches that email or id.']);
    $malformed = $this->postJson('/api/friends/requests', ['email' => 'not an email'])->assertUnprocessable();

    expect($byEmail->getContent())->toBe($byId->getContent())
        ->and($malformed->getContent())->toBe($byId->getContent())
        ->and($byId->json())->toBe([
            'message' => 'No player matches that email or id.',
            'errors' => ['player' => ['No player matches that email or id.']],
        ])
        ->and(FriendRequest::query()->count())->toBe(0);
});

it('refuses a request to yourself', function (string $field) {
    $body = $field === 'email' ? ['email' => 'SAM@example.com'] : ['user_id' => $this->me->id];

    $this->postJson('/api/friends/requests', $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['player' => 'You cannot add yourself.']);

    expect(FriendRequest::query()->count())->toBe(0);
})->with(['email', 'user_id']);

it('refuses a request to a friend and creates no row', function () {
    friendsSendBefriend($this->ana, $this->me);

    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['player' => 'You are already friends.']);

    expect(FriendRequest::query()->count())->toBe(0)
        ->and(Friendship::query()->count())->toBe(1);
});

it('refuses a second request to the same player and keeps one row', function () {
    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertCreated();

    $this->postJson('/api/friends/requests', ['email' => 'ana@example.com'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['player' => 'A request is already pending.']);

    expect(FriendRequest::query()->count())->toBe(1);
});

it('accepts the pending request of the other player instead of sending one', function () {
    $theirs = FriendRequest::query()->create(['sender_id' => $this->ana->id, 'receiver_id' => $this->me->id]);

    $response = $this->postJson('/api/friends/requests', ['email' => 'ana@example.com'])->assertOk();

    [$one, $two] = Friendship::pair($this->me->id, $this->ana->id);
    expect($response->json('request.id'))->toBe($theirs->id)
        ->and($response->json('request.status'))->toBe('accepted')
        ->and($response->json('request.direction'))->toBe('incoming')
        ->and($response->json('request.user'))->toBe(['id' => $this->ana->id, 'name' => 'Ana Winger'])
        ->and(Friendship::query()->where('user_one_id', $one)->where('user_two_id', $two)->count())->toBe(1)
        ->and(Friendship::query()->count())->toBe(1)
        ->and(FriendRequest::query()->count())->toBe(0);
});

it('lets the sender send again after a decline', function () {
    $id = $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertCreated()->json('request.id');

    $this->actingAs($this->ana);
    $this->postJson("/api/friends/requests/{$id}/decline")->assertOk();

    $this->actingAs($this->me);
    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertCreated();

    expect(FriendRequest::query()->count())->toBe(1);
});

it('throttles sends to 10 a minute per player, whatever they answer', function () {
    foreach (range(1, 10) as $i) {
        $this->postJson('/api/friends/requests', ['email' => "nobody{$i}@example.com"])->assertUnprocessable();
    }
    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertTooManyRequests();

    $this->actingAs($this->ana);
    $this->postJson('/api/friends/requests', ['user_id' => $this->me->id])->assertCreated();
});

it('answers 401 to a guest send', function () {
    Auth::guard('web')->forgetUser();
    app('auth')->forgetGuards();

    $this->postJson('/api/friends/requests', ['user_id' => $this->ana->id])->assertUnauthorized();
    expect(FriendRequest::query()->count())->toBe(0);
});
