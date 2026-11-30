<?php

use App\Enums\Board;
use App\Enums\DuelStatus;
use App\Enums\Game;
use App\Enums\NotificationType;
use App\Events\Realtime\SessionsEnded;
use App\Models\ContentReport;
use App\Models\Duel;
use App\Models\FriendRequest;
use App\Models\Friendship;
use App\Models\LeaderboardEntry;
use App\Models\Notification;
use App\Models\Play;
use App\Models\Puzzle;
use App\Models\RoundSet;
use App\Models\User;
use App\Models\WordSuggestion;
use App\Notifications\Notifier;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    // Sanctum treats requests from local-footy-knowledge.com as the SPA (session + CSRF).
    $this->withHeader('Referer', 'https://local-footy-knowledge.com');
    // phpunit.xml pins the array driver; the session assertions need the sessions table.
    config(['session.driver' => 'database']);

    $this->user = User::factory()->create(['name' => 'Sam Keeper', 'email' => 'sam@example.com', 'password' => 'secret123']);
    $this->actingAs($this->user);
});

/** A sessions row that stands in for another device of the user. */
function accountSeedSession(User $user): string
{
    $id = Str::random(40);
    DB::table('sessions')->insert([
        'id' => $id,
        'user_id' => $user->id,
        'ip_address' => '203.0.113.7',
        'user_agent' => 'Other device',
        'payload' => base64_encode(serialize(['_token' => Str::random(40)])),
        'last_activity' => time(),
    ]);

    return $id;
}

/** @return list<string> */
function accountSessionIds(User $user): array
{
    return DB::table('sessions')->where('user_id', $user->id)->pluck('id')->all();
}

/** The id of the session the response set: the one the request ended on. */
function accountCurrentSessionId(TestResponse $response): string
{
    $cookie = $response->getCookie(config('session.cookie'));
    expect($cookie)->not->toBeNull();

    return (string) $cookie->getValue();
}

/** Calls GET /api/auth/me with only the session cookie, as the browser does after the response. */
function accountMe(string $sessionId): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withCookie(config('session.cookie'), $sessionId)->getJson('/api/auth/me');
}

// Name

it('changes the name', function (string $name) {
    $this->putJson('/api/account/name', ['name' => $name])
        ->assertOk()
        ->assertJsonPath('user.id', $this->user->id)
        ->assertJsonPath('user.name', $name);

    expect($this->user->fresh()->name)->toBe($name);
})->with(['one character' => 'S', 'twenty characters' => '12345678901234567890']);

it('answers a name change with only id, name and email', function () {
    $response = $this->putJson('/api/account/name', ['name' => 'New Name'])->assertOk();

    expect(array_keys($response->json('user')))->toBe(['id', 'name', 'email'])
        ->and(array_keys($response->json()))->toBe(['user']);
});

it('refuses an empty, blank or too long name and keeps the stored one', function (string $name) {
    $this->putJson('/api/account/name', ['name' => $name])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');

    expect($this->user->fresh()->name)->toBe('Sam Keeper');
})->with(['empty' => '', 'blank' => '   ', '21 characters' => '123456789012345678901']);

it('shows the new name on the leaderboard', function () {
    seedContent();
    $game = startGame($this->user);
    play($game['id'], 'finish')->assertOk();

    $this->putJson('/api/account/name', ['name' => 'Renamed'])->assertOk();

    $rows = $this->getJson('/api/leaderboard')->assertOk()->json('data');
    expect(array_column($rows, 'name'))->toBe(['Renamed']);
});

// Email

it('changes the email with the right current password and marks it unverified', function () {
    expect($this->user->email_verified_at)->not->toBeNull();

    $this->putJson('/api/account/email', ['email' => 'new@example.com', 'current_password' => 'secret123'])
        ->assertOk()
        ->assertJsonPath('user.email', 'new@example.com')
        ->assertJsonPath('user.id', $this->user->id);

    $fresh = $this->user->fresh();
    expect($fresh->email)->toBe('new@example.com')
        ->and($fresh->email_verified_at)->toBeNull();
});

it('keeps the verification when the email stays the same', function () {
    $this->putJson('/api/account/email', ['email' => 'sam@example.com', 'current_password' => 'secret123'])
        ->assertOk()
        ->assertJsonPath('user.email', 'sam@example.com');

    expect($this->user->fresh()->email_verified_at)->not->toBeNull();
});

it('refuses an email change with a wrong current password', function () {
    $this->putJson('/api/account/email', ['email' => 'new@example.com', 'current_password' => 'wrong'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('current_password');

    expect($this->user->fresh()->email)->toBe('sam@example.com');
});

it('refuses a taken, malformed or too long email and keeps the stored one', function (string $email) {
    User::factory()->create(['email' => 'taken@example.com']);

    $this->putJson('/api/account/email', ['email' => $email, 'current_password' => 'secret123'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');

    expect($this->user->fresh()->email)->toBe('sam@example.com');
})->with([
    'taken' => 'taken@example.com',
    'malformed' => 'not-an-email',
    '256 characters' => str_repeat('a', 251).'@b.co',
]);

// Password

it('changes the password, keeps this session and ends every other one', function () {
    $other = User::factory()->create();
    $oldToken = $this->user->remember_token;
    $oldHash = $this->user->password;
    accountSeedSession($this->user);
    accountSeedSession($this->user);
    $othersSession = accountSeedSession($other);

    $response = $this->putJson('/api/account/password', [
        'current_password' => 'secret123', 'password' => 'newsecret456', 'password_confirmation' => 'newsecret456',
    ])->assertOk()->assertJsonPath('user.id', $this->user->id);

    $currentId = accountCurrentSessionId($response);
    expect(accountSessionIds($this->user))->toBe([$currentId])
        ->and(accountSessionIds($other))->toBe([$othersSession]);

    $fresh = $this->user->fresh();
    expect($fresh->password)->not->toBe($oldHash)
        ->and($fresh->remember_token)->not->toBe($oldToken)
        ->and(Auth::guard('web')->getProvider()->retrieveByToken($this->user->id, $oldToken))->toBeNull();

    accountMe($currentId)->assertOk()->assertJsonPath('user.id', $this->user->id);
    expect(accountSessionIds($this->user))->toBe([$currentId]);

    $this->postJson('/api/auth/login', ['email' => 'sam@example.com', 'password' => 'secret123'])
        ->assertUnprocessable();
    $this->postJson('/api/auth/login', ['email' => 'sam@example.com', 'password' => 'newsecret456'])
        ->assertOk();
});

it('refuses a password change with a wrong current password', function () {
    $hash = $this->user->password;

    $this->putJson('/api/account/password', [
        'current_password' => 'wrong', 'password' => 'newsecret456', 'password_confirmation' => 'newsecret456',
    ])->assertUnprocessable()->assertJsonValidationErrors('current_password');

    expect($this->user->fresh()->password)->toBe($hash);
});

it('refuses a short or unconfirmed new password', function (string $password, string $confirmation) {
    $hash = $this->user->password;

    $this->putJson('/api/account/password', [
        'current_password' => 'secret123', 'password' => $password, 'password_confirmation' => $confirmation,
    ])->assertUnprocessable()->assertJsonValidationErrors('password');

    expect($this->user->fresh()->password)->toBe($hash);
})->with([
    'seven characters' => ['1234567', '1234567'],
    'not confirmed' => ['newsecret456', 'something else'],
]);

// Log out other devices

it('logs out the other devices and keeps this one', function () {
    $other = User::factory()->create();
    $oldToken = $this->user->remember_token;
    accountSeedSession($this->user);
    accountSeedSession($this->user);
    $othersSession = accountSeedSession($other);

    $response = $this->postJson('/api/account/logout-other-devices')
        ->assertOk()
        ->assertJsonPath('user.id', $this->user->id);

    $currentId = accountCurrentSessionId($response);
    expect(accountSessionIds($this->user))->toBe([$currentId])
        ->and(accountSessionIds($other))->toBe([$othersSession])
        ->and($this->user->fresh()->remember_token)->not->toBe($oldToken)
        ->and(Auth::guard('web')->getProvider()->retrieveByToken($this->user->id, $oldToken))->toBeNull();

    accountMe($currentId)->assertOk()->assertJsonPath('user.id', $this->user->id);
});

it('hands this device a new remember cookie when it had one', function () {
    $recaller = Auth::guard('web')->getRecallerName();
    $login = $this->postJson('/api/auth/login', [
        'email' => 'sam@example.com', 'password' => 'secret123', 'remember' => true,
    ])->assertOk();
    $oldCookie = $login->getCookie($recaller);
    expect($oldCookie)->not->toBeNull();
    $oldToken = $this->user->fresh()->remember_token;

    $response = $this->withCredentials()
        ->withCookie($recaller, (string) $oldCookie->getValue())
        ->postJson('/api/account/logout-other-devices')
        ->assertOk();

    $newToken = $this->user->fresh()->remember_token;
    $newCookie = $response->getCookie($recaller);
    expect($newToken)->not->toBe($oldToken)
        ->and($newCookie)->not->toBeNull()
        ->and((string) $newCookie->getValue())->toContain($newToken)
        ->and((string) $newCookie->getValue())->not->toContain($oldToken);
});

it('hands this device no remember cookie when it had none', function () {
    $recaller = Auth::guard('web')->getRecallerName();

    $response = $this->postJson('/api/account/logout-other-devices')->assertOk();

    expect($response->getCookie($recaller))->toBeNull();
});

// Sessions ended on the other devices (a private event on users.{id}: the other devices' open tabs check their session)

it('tells the player\'s channel once that the other sessions ended', function (string $method, string $path, array $body) {
    Event::fake([SessionsEnded::class]);
    $other = User::factory()->create();
    accountSeedSession($this->user);

    $this->json($method, $path, $body)->assertOk();

    Event::assertDispatchedTimes(SessionsEnded::class, 1);
    Event::assertDispatched(
        SessionsEnded::class,
        fn (SessionsEnded $event) => $event->userId === $this->user->id
            && $event->broadcastAs() === 'session.ended'
            && $event->broadcastOn() == [new PrivateChannel('users.'.$this->user->id)]
            && $event->broadcastWith() === [],
    );
    Event::assertNotDispatched(SessionsEnded::class, fn (SessionsEnded $event) => $event->userId === $other->id);
})->with([
    'log out other devices' => ['POST', '/api/account/logout-other-devices', []],
    'password change' => ['PUT', '/api/account/password', [
        'current_password' => 'secret123', 'password' => 'newsecret456', 'password_confirmation' => 'newsecret456',
    ]],
]);

it('tells nobody when the account change is refused or does not end sessions', function () {
    Event::fake([SessionsEnded::class]);

    $this->putJson('/api/account/password', [
        'current_password' => 'wrong', 'password' => 'newsecret456', 'password_confirmation' => 'newsecret456',
    ])->assertUnprocessable();
    $this->putJson('/api/account/name', ['name' => 'New Name'])->assertOk();
    $this->putJson('/api/account/email', ['email' => 'new@example.com', 'current_password' => 'secret123'])->assertOk();

    Event::assertNotDispatched(SessionsEnded::class);
});

it('queues the session event after the commit and carries no data', function () {
    $event = new SessionsEnded($this->user->id);

    expect($event)->toBeInstanceOf(ShouldBroadcast::class)
        ->and($event)->toBeInstanceOf(ShouldDispatchAfterCommit::class)
        ->and($event->broadcastWith())->toBe([])
        ->and(json_encode(get_object_vars($event)))->toBe('{"userId":'.$this->user->id.'}');
});

// Delete

it('deletes the account with everything it owns, without a foreign key error', function () {
    seedContent();
    $other = User::factory()->create(['name' => 'Other Player']);

    $mine = startGame($this->user);
    play($mine['id'], 'steps/guess', ['guess' => 'nobody'])->assertOk();
    play($mine['id'], 'report', ['round' => 'quickfire', 'target' => 'q:3', 'note' => 'Two options are right.'])->assertNoContent();
    play($mine['id'], 'finish')->assertOk();
    $mySet = Play::query()->findOrFail($mine['id'])->round_set_id;
    WordSuggestion::query()->create([
        'user_id' => $this->user->id, 'round_id' => playRoundOf($mine['id'], Game::LongestWord)->round_id, 'word' => 'XY',
    ]);
    LeaderboardEntry::query()->create([
        'board' => Board::AllTime, 'period_key' => 'all', 'user_id' => $this->user->id, 'score' => 50, 'plays' => 1,
    ]);

    $theirs = startGame($other);
    $theirSet = Play::query()->findOrFail($theirs['id'])->round_set_id;
    $theirSuggestion = WordSuggestion::query()->create([
        'user_id' => $other->id, 'round_id' => playRoundOf($theirs['id'], Game::LongestWord)->round_id, 'word' => 'ZZ',
        'reviewed_by' => $this->user->id,
    ]);
    $duel = Duel::query()->create([
        'round_set_id' => $theirSet, 'challenger_id' => $this->user->id, 'opponent_id' => $other->id,
        'status' => DuelStatus::Finished, 'winner_id' => $this->user->id,
    ]);
    $puzzle = Puzzle::query()->firstOrFail();
    Puzzle::query()->whereKey($puzzle->id)->update(['created_by' => $this->user->id]);
    $puzzles = Puzzle::query()->count();
    $notifier = app(Notifier::class);
    $notifier->send($this->user, NotificationType::Test);
    $notifier->send($this->user, NotificationType::Test);
    $theirNotification = $notifier->send($other, NotificationType::Test);

    $seeded = accountSeedSession($this->user);
    $this->actingAs($this->user);
    $names = array_column($this->getJson('/api/leaderboard')->assertOk()->json('data'), 'name');
    expect($names)->toBe(['Sam Keeper']);

    $response = $this->deleteJson('/api/account', ['current_password' => 'secret123'])->assertNoContent();
    expect($response->getContent())->toBe('');

    expect(User::query()->find($this->user->id))->toBeNull()
        ->and(DB::table('sessions')->where('user_id', $this->user->id)->count())->toBe(0)
        ->and(DB::table('sessions')->where('id', $seeded)->exists())->toBeFalse()
        ->and(Play::query()->where('user_id', $this->user->id)->count())->toBe(0)
        ->and(ContentReport::query()->count())->toBe(0)
        ->and(WordSuggestion::query()->where('user_id', $this->user->id)->count())->toBe(0)
        ->and(LeaderboardEntry::query()->count())->toBe(0)
        ->and(Duel::query()->find($duel->id))->toBeNull()
        ->and(Play::query()->pluck('id')->all())->toBe([$theirs['id']])
        ->and(RoundSet::query()->pluck('id')->all())->toBe([$theirSet])
        ->and(Puzzle::query()->count())->toBe($puzzles)
        ->and(Puzzle::query()->findOrFail($puzzle->id)->created_by)->toBeNull()
        ->and(WordSuggestion::query()->sole()->id)->toBe($theirSuggestion->id)
        ->and($theirSuggestion->fresh()->reviewed_by)->toBeNull()
        ->and(RoundSet::query()->whereKey($mySet)->exists())->toBeFalse()
        ->and(Notification::query()->pluck('id')->all())->toBe([$theirNotification->id]);

    $this->postJson('/api/auth/login', ['email' => 'sam@example.com', 'password' => 'secret123'])
        ->assertUnprocessable();

    $this->actingAs($other);
    $names = array_column($this->getJson('/api/leaderboard')->assertOk()->json('data'), 'name');
    expect($names)->not->toContain('Sam Keeper');
});

it('deletes every friendship and friend request of the account, and only those', function () {
    $ana = User::factory()->create(['name' => 'Ana Winger']);
    $bo = User::factory()->create(['name' => 'Bo Striker']);
    $cy = User::factory()->create(['name' => 'Cy Sweeper']);
    $di = User::factory()->create(['name' => 'Di Libero']);
    $pair = fn (User $a, User $b) => array_combine(['user_one_id', 'user_two_id'], Friendship::pair($a->id, $b->id));

    // Friendships with the account on either side of the ordered pair, requests in both directions.
    Friendship::query()->create($pair($this->user, $ana));
    Friendship::query()->create($pair($bo, $this->user));
    FriendRequest::query()->create(['sender_id' => $this->user->id, 'receiver_id' => $cy->id]);
    FriendRequest::query()->create(['sender_id' => $di->id, 'receiver_id' => $this->user->id]);
    // Rows among the other players.
    $kept = Friendship::query()->create($pair($ana, $bo));
    $keptRequest = FriendRequest::query()->create(['sender_id' => $cy->id, 'receiver_id' => $ana->id]);

    $this->deleteJson('/api/account', ['current_password' => 'secret123'])->assertNoContent();

    $id = $this->user->id;
    expect(Friendship::query()->where('user_one_id', $id)->orWhere('user_two_id', $id)->count())->toBe(0)
        ->and(FriendRequest::query()->where('sender_id', $id)->orWhere('receiver_id', $id)->count())->toBe(0)
        ->and(Friendship::query()->pluck('id')->all())->toBe([$kept->id])
        ->and(FriendRequest::query()->pluck('id')->all())->toBe([$keptRequest->id]);

    foreach ([$ana, $bo, $cy, $di] as $other) {
        $this->actingAs($other);
        $friends = $this->getJson('/api/friends')->assertOk()->json('friends');
        $requests = $this->getJson('/api/friends/requests')->assertOk()->json();
        $ids = [
            ...array_column($friends, 'id'),
            ...array_column(array_column($requests['incoming'], 'user'), 'id'),
            ...array_column(array_column($requests['outgoing'], 'user'), 'id'),
        ];
        expect($ids)->not->toContain($id);
    }
});

it('refuses to delete with a wrong current password', function () {
    $this->deleteJson('/api/account', ['current_password' => 'wrong'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('current_password');

    expect(User::query()->find($this->user->id))->not->toBeNull();
    $this->postJson('/api/auth/login', ['email' => 'sam@example.com', 'password' => 'secret123'])->assertOk();
});

// Guests and limits

it('answers 401 to guests on every account endpoint', function (string $method, string $uri) {
    Auth::guard('web')->forgetUser();
    app('auth')->forgetGuards();

    $this->json($method, $uri)->assertUnauthorized();
})->with([
    ['PUT', '/api/account/name'],
    ['PUT', '/api/account/email'],
    ['PUT', '/api/account/password'],
    ['POST', '/api/account/logout-other-devices'],
    ['DELETE', '/api/account'],
]);

it('throttles name changes to 10 a minute', function () {
    foreach (range(1, 10) as $i) {
        $this->putJson('/api/account/name', ['name' => "Name {$i}"])->assertOk();
    }
    $this->putJson('/api/account/name', ['name' => 'One too many'])->assertTooManyRequests();
});

it('throttles log out of other devices to 5 a minute', function () {
    foreach (range(1, 5) as $_) {
        $this->postJson('/api/account/logout-other-devices')->assertOk();
    }
    $this->postJson('/api/account/logout-other-devices')->assertTooManyRequests();
});

it('throttles the endpoints that check the password to 5 wrong tries a minute', function (string $method, string $uri, array $body) {
    foreach (range(1, 5) as $_) {
        $this->json($method, $uri, $body)->assertUnprocessable()->assertJsonValidationErrors('current_password');
    }
    $this->json($method, $uri, $body)->assertTooManyRequests();
})->with([
    'email' => ['PUT', '/api/account/email', ['email' => 'new@example.com', 'current_password' => 'wrong']],
    'password' => ['PUT', '/api/account/password', ['current_password' => 'wrong', 'password' => 'newsecret456', 'password_confirmation' => 'newsecret456']],
    'delete' => ['DELETE', '/api/account', ['current_password' => 'wrong']],
]);

it('counts the password guesses of the three endpoints together', function () {
    foreach (range(1, 3) as $_) {
        $this->putJson('/api/account/email', ['email' => 'new@example.com', 'current_password' => 'wrong'])->assertUnprocessable();
    }
    foreach (range(1, 2) as $_) {
        $this->putJson('/api/account/password', [
            'current_password' => 'wrong', 'password' => 'newsecret456', 'password_confirmation' => 'newsecret456',
        ])->assertUnprocessable();
    }

    $this->deleteJson('/api/account', ['current_password' => 'secret123'])->assertTooManyRequests();
    expect(User::query()->find($this->user->id))->not->toBeNull();
});

// No secrets

it('never returns a password, a hash or a remember token', function () {
    $oldHash = $this->user->password;
    $oldToken = $this->user->remember_token;

    $responses = [
        $this->putJson('/api/account/name', ['name' => 'New Name']),
        $this->putJson('/api/account/email', ['email' => 'new@example.com', 'current_password' => 'secret123']),
        $this->putJson('/api/account/password', [
            'current_password' => 'secret123', 'password' => 'newsecret456', 'password_confirmation' => 'newsecret456',
        ]),
        $this->postJson('/api/account/logout-other-devices'),
    ];

    $fresh = $this->user->fresh();
    foreach ($responses as $response) {
        $response->assertOk()
            ->assertJsonMissingPath('user.password')
            ->assertJsonMissingPath('user.remember_token');
        $body = $response->getContent();
        expect($body)->not->toContain($oldHash)
            ->and($body)->not->toContain($fresh->password)
            ->and($body)->not->toContain($oldToken)
            ->and($body)->not->toContain($fresh->remember_token)
            ->and($body)->not->toContain('newsecret456');
    }
});
