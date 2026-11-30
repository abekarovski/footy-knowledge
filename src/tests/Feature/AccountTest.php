<?php

use App\Accounts\AccountDeleter;
use App\Enums\Board;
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
use App\Models\PlayRound;
use App\Models\Puzzle;
use App\Models\RoundSet;
use App\Models\User;
use App\Models\WordSuggestion;
use App\Notifications\Notifier;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Cookie\CookieValuePrefix;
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

dataset('deleted player names', [
    'as stored' => 'Deleted player',
    'lower case' => 'deleted player',
    'upper case' => 'DELETED PLAYER',
    'mixed case' => 'dElEtEd PlAyEr',
    'surrounding spaces' => '  Deleted player  ',
    'two spaces' => 'Deleted  player',
    'no-break space' => "Deleted\u{00A0}player",
    'zero-width space and a space' => "Deleted\u{200B} player",
    'zero-width space inside a word' => "Dele\u{200B}ted player",
    'zero-width space instead of the space' => "Deleted\u{200B}player",
    'fullwidth letter' => "\u{FF24}eleted player",
    'ideographic space' => "Deleted\u{3000}player",
]);

it('refuses the name of a deleted account in any letter case or spacing and keeps the stored one', function (string $name) {
    $this->putJson('/api/account/name', ['name' => $name])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');

    expect($this->user->fresh()->name)->toBe('Sam Keeper');
})->with('deleted player names');

it('refuses to register with the name of a deleted account in any letter case or spacing', function (string $name) {
    $this->postJson('/api/auth/register', [
        'name' => $name, 'email' => 'new@example.com', 'password' => 'secret789', 'password_confirmation' => 'secret789',
    ])->assertUnprocessable()->assertJsonValidationErrors('name')->assertJsonMissingValidationErrors(['email', 'password']);

    expect(User::query()->where('email', 'new@example.com')->exists())->toBeFalse()
        ->and(User::query()->count())->toBe(1);
})->with('deleted player names');

it('takes a name that only adds punctuation to the name of a deleted account', function () {
    $this->putJson('/api/account/name', ['name' => 'Deleted player.'])->assertOk()->assertJsonPath('user.name', 'Deleted player.');
    expect($this->user->fresh()->name)->toBe('Deleted player.');

    $this->postJson('/api/auth/register', [
        'name' => 'Deleted player.', 'email' => 'new@example.com', 'password' => 'secret789', 'password_confirmation' => 'secret789',
    ])->assertCreated()->assertJsonPath('user.name', 'Deleted player.');
});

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

dataset('deleted e2e emails', [
    'as stored' => 'deleted-5@e2e.test',
    'other letter case' => 'DELETED-5@E2E.Test',
]);

it('refuses the email of a deleted e2e account in any letter case and keeps the stored one', function (string $email) {
    $this->putJson('/api/account/email', ['email' => $email, 'current_password' => 'secret123'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email' => 'That address is reserved for deleted accounts.']);

    expect($this->user->fresh()->email)->toBe('sam@example.com');
})->with('deleted e2e emails');

it('refuses to register with the email of a deleted e2e account in any letter case', function (string $email) {
    $this->postJson('/api/auth/register', [
        'name' => 'New Player', 'email' => $email, 'password' => 'secret789', 'password_confirmation' => 'secret789',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['email' => 'That address is reserved for deleted accounts.'])
        ->assertJsonMissingValidationErrors(['name', 'password']);

    expect(User::query()->count())->toBe(1);
})->with('deleted e2e emails');

it('takes an email that only resembles the email of a deleted e2e account', function (string $email) {
    $this->putJson('/api/account/email', ['email' => $email, 'current_password' => 'secret123'])
        ->assertOk()
        ->assertJsonPath('user.email', $email);
    expect($this->user->fresh()->email)->toBe($email);

    $this->postJson('/api/auth/register', [
        'name' => 'New Player', 'email' => "new.{$email}", 'password' => 'secret789', 'password_confirmation' => 'secret789',
    ])->assertCreated()->assertJsonPath('user.email', "new.{$email}");
})->with([
    'no id' => 'deleted-x@e2e.test',
    'another domain' => 'deleted-5@example.com',
    'a subdomain' => 'deleted-5@e2e.test.example.com',
]);

it('deletes an e2e account after someone tried to register its deleted address', function () {
    $player = User::factory()->create(['email' => 'a@e2e.test', 'password' => 'secret123']);
    $this->actingAs($player);

    $this->postJson('/api/auth/register', [
        'name' => 'Squatter', 'email' => "deleted-{$player->id}@e2e.test", 'password' => 'secret789', 'password_confirmation' => 'secret789',
    ])->assertUnprocessable()->assertJsonValidationErrors('email');

    $this->deleteJson('/api/account', ['current_password' => 'secret123'])->assertNoContent();

    expect(User::withTrashed()->findOrFail($player->id)->email)->toBe("deleted-{$player->id}@e2e.test");
});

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

/**
 * GET /api/auth/me as a new browser request that sends only these cookies (none: a request with no session).
 * The session store and the guards start empty, so nothing of an earlier request in this test carries over.
 *
 * @param  array<string, string>  $cookies
 */
function accountFreshMe(array $cookies = []): TestResponse
{
    app('auth')->forgetGuards();
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');

    $key = app('encrypter')->getKey();
    $encrypted = [];
    foreach ($cookies as $name => $value) {
        $encrypted[$name] = encrypt(CookieValuePrefix::create($name, $key).$value, false);
    }

    return test()->call('GET', '/api/auth/me', [], $encrypted, [], [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_REFERER' => 'https://local-footy-knowledge.com',
    ]);
}

/** A sessions row that logs the user in on the web guard, as a session that survived the delete would. */
function accountLoggedInSession(int $userId): string
{
    $id = Str::random(40);
    DB::table('sessions')->insert([
        'id' => $id,
        'user_id' => $userId,
        'ip_address' => '203.0.113.7',
        'user_agent' => 'Other device',
        'payload' => base64_encode((string) json_encode([
            '_token' => Str::random(40),
            Auth::guard('web')->getName() => $userId,
        ])),
        'last_activity' => time(),
    ]);

    return $id;
}

/**
 * Both plays of a duel and their rounds, every column a delete must keep.
 *
 * @return array{plays: list<array<string, mixed>>, rounds: list<array<string, mixed>>}
 */
function accountDuelScores(Duel $duel): array
{
    $plays = Play::query()->where('round_set_id', $duel->round_set_id)->orderBy('id');

    return [
        'plays' => DB::table('plays')->whereIn('id', $plays->clone()->select('id'))->orderBy('id')
            ->get(['id', 'user_id', 'round_set_id', 'started_at', 'finished_at', 'total_score'])
            ->map(fn ($row) => (array) $row)->all(),
        'rounds' => DB::table('play_rounds')->whereIn('play_id', $plays->clone()->select('id'))->orderBy('id')
            ->get(['id', 'play_id', 'round_id', 'score', 'started_at', 'finished_at'])
            ->map(fn ($row) => (array) $row)->all(),
    ];
}

/**
 * The answers on a player's duel play: guess rows and play_rounds.state per round.
 *
 * @return array{guesses: list<array<string, mixed>>, states: list<mixed>}
 */
function accountDuelAnswers(Duel $duel, User $player): array
{
    $play = Play::query()->where('round_set_id', $duel->round_set_id)->where('user_id', $player->id)->sole();
    $rounds = PlayRound::query()->where('play_id', $play->id)->orderBy('id');

    return [
        'guesses' => DB::table('guesses')->whereIn('play_round_id', $rounds->clone()->select('id'))->orderBy('id')
            ->get()->map(fn ($row) => (array) $row)->all(),
        'states' => $rounds->clone()->pluck('state')->all(),
    ];
}

it('soft deletes the account: an anonymised row stays and everything it owns goes', function () {
    seedContent();
    $other = User::factory()->create(['name' => 'Other Player']);
    $id = $this->user->id;
    expect($this->user->remember_token)->not->toBeNull()
        ->and($this->user->email_verified_at)->not->toBeNull();

    $mine = startGame($this->user);
    play($mine['id'], 'steps/guess', ['guess' => 'nobody'])->assertOk();
    play($mine['id'], 'report', ['round' => 'quickfire', 'target' => 'q:3', 'note' => 'Two options are right.'])->assertNoContent();
    play($mine['id'], 'finish')->assertOk();
    $mySet = Play::query()->findOrFail($mine['id'])->round_set_id;
    WordSuggestion::query()->create([
        'user_id' => $id, 'round_id' => playRoundOf($mine['id'], Game::LongestWord)->round_id, 'word' => 'XY',
    ]);
    LeaderboardEntry::query()->create([
        'board' => Board::AllTime, 'period_key' => 'all', 'user_id' => $id, 'score' => 50, 'plays' => 1,
    ]);

    $theirs = startGame($other);
    $theirSet = Play::query()->findOrFail($theirs['id'])->round_set_id;
    $theirSuggestion = WordSuggestion::query()->create([
        'user_id' => $other->id, 'round_id' => playRoundOf($theirs['id'], Game::LongestWord)->round_id, 'word' => 'ZZ',
        'reviewed_by' => $id,
    ]);
    $duel = accountDuel($this->user, $other, $this->user);
    $duelPlays = Play::query()->where('round_set_id', $duel->round_set_id)->orderBy('id')->pluck('id')->all();
    $puzzle = Puzzle::query()->firstOrFail();
    Puzzle::query()->whereKey($puzzle->id)->update(['created_by' => $id]);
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

    $trashed = User::withTrashed()->find($id);
    $row = DB::table('users')->where('id', $id)->sole();
    expect($trashed)->not->toBeNull()
        ->and($trashed->trashed())->toBeTrue()
        ->and($row->deleted_at)->not->toBeNull()
        ->and($trashed->name)->toBe('Deleted player')
        ->and($trashed->email)->toBe("deleted-{$id}")
        ->and($trashed->email)->not->toBe('sam@example.com')
        ->and($row->password)->toBe('')
        ->and($row->remember_token)->toBeNull()
        ->and($row->email_verified_at)->toBeNull()
        ->and(User::query()->find($id))->toBeNull()
        ->and(DB::table('sessions')->where('user_id', $id)->count())->toBe(0)
        ->and(DB::table('sessions')->where('id', $seeded)->exists())->toBeFalse()
        ->and(Play::query()->find($mine['id']))->toBeNull()
        ->and(RoundSet::query()->whereKey($mySet)->exists())->toBeFalse()
        ->and(ContentReport::query()->count())->toBe(0)
        ->and(WordSuggestion::query()->where('user_id', $id)->count())->toBe(0)
        ->and(LeaderboardEntry::query()->count())->toBe(0)
        ->and(Duel::query()->find($duel->id))->not->toBeNull()
        ->and(RoundSet::query()->whereKey($duel->round_set_id)->exists())->toBeTrue()
        ->and(Play::query()->orderBy('id')->pluck('id')->all())->toBe([$theirs['id'], ...$duelPlays])
        ->and(RoundSet::query()->orderBy('id')->pluck('id')->all())->toBe([$theirSet, $duel->round_set_id])
        ->and(Puzzle::query()->count())->toBe($puzzles)
        ->and(Puzzle::query()->findOrFail($puzzle->id)->created_by)->toBeNull()
        ->and(WordSuggestion::query()->sole()->id)->toBe($theirSuggestion->id)
        ->and($theirSuggestion->fresh()->reviewed_by)->toBeNull()
        ->and(Notification::query()->pluck('id')->all())->toBe([$theirNotification->id]);

    $this->actingAs($other);
    $names = array_column($this->getJson('/api/leaderboard')->assertOk()->json('data'), 'name');
    expect($names)->not->toContain('Sam Keeper')
        ->and($names)->not->toContain('Deleted player');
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

it('keeps every duel of the deleted player with both plays and both scores', function () {
    $other = User::factory()->create(['name' => 'Other Player']);
    $third = User::factory()->create(['name' => 'Third Player']);
    $duels = [
        'challenger and winner' => accountDuel($this->user, $other, $this->user),
        'opponent, the other won' => accountDuel($other, $this->user, $other),
        'opponent of a draw' => accountDuel($third, $this->user, null),
    ];
    $before = array_map(fn (Duel $duel) => [
        'duel' => DB::table('duels')->where('id', $duel->id)->sole(),
        'scores' => accountDuelScores($duel),
    ], $duels);

    $this->deleteJson('/api/account', ['current_password' => 'secret123'])->assertNoContent();

    foreach ($duels as $role => $duel) {
        $scores = accountDuelScores($duel);
        expect(DB::table('duels')->where('id', $duel->id)->first())->toEqual($before[$role]['duel'], $role)
            ->and(RoundSet::query()->whereKey($duel->round_set_id)->exists())->toBeTrue($role)
            ->and(count($scores['plays']))->toBe(2, $role)
            ->and(count($scores['rounds']))->toBe(4, $role)
            ->and($scores)->toBe($before[$role]['scores'], $role);
    }
});

it("removes the deleted player's answers on a duel and leaves the other player's", function () {
    $other = User::factory()->create(['name' => 'Other Player']);
    $won = accountDuel($this->user, $other, $this->user);
    $lost = accountDuel($other, $this->user, $other);
    $theirs = [accountDuelAnswers($won, $other), accountDuelAnswers($lost, $other)];
    $mine = [accountDuelAnswers($won, $this->user), accountDuelAnswers($lost, $this->user)];
    foreach ($mine as $answers) {
        expect($answers['guesses'])->toHaveCount(2)
            ->and($answers['states'])->each->not->toBeNull();
    }

    $this->deleteJson('/api/account', ['current_password' => 'secret123'])->assertNoContent();

    foreach ([$won, $lost] as $i => $duel) {
        $after = accountDuelAnswers($duel, $this->user);
        expect($after['guesses'])->toBe([])
            ->and($after['states'])->toBe([null, null])
            ->and(accountDuelAnswers($duel, $other))->toBe($theirs[$i]);
    }
});

it('shows a deleted account as Deleted player and finds it by no lookup', function () {
    $other = User::factory()->create(['name' => 'Other Player']);
    $won = accountDuel($this->user, $other, $this->user);
    $lost = accountDuel($other, $this->user, $other);
    $id = $this->user->id;

    $this->deleteJson('/api/account', ['current_password' => 'secret123'])->assertNoContent();

    $won = $won->fresh();
    $lost = $lost->fresh();
    $myPlay = Play::query()->where('round_set_id', $won->round_set_id)->where('user_id', $id)->sole();
    expect($won->challenger->name)->toBe('Deleted player')
        ->and($won->winner->name)->toBe('Deleted player')
        ->and($won->opponent->name)->toBe('Other Player')
        ->and($lost->opponent->name)->toBe('Deleted player')
        ->and($lost->challenger->name)->toBe('Other Player')
        ->and($lost->winner->name)->toBe('Other Player')
        ->and($myPlay->user->name)->toBe('Deleted player')
        ->and(User::query()->find($id))->toBeNull()
        ->and(User::query()->where('email', 'sam@example.com')->exists())->toBeFalse()
        ->and(User::query()->where('name', 'Sam Keeper')->exists())->toBeFalse()
        ->and(User::withTrashed()->where('name', 'Sam Keeper')->exists())->toBeFalse();
});

it('lets several deleted accounts exist', function () {
    $second = User::factory()->create(['name' => 'Second', 'email' => 'second@example.com', 'password' => 'secret456']);

    $this->deleteJson('/api/account', ['current_password' => 'secret123'])->assertNoContent();
    // The delete logged the web guard out; current_password checks that guard.
    $this->actingAs($second, 'web');
    $this->deleteJson('/api/account', ['current_password' => 'secret456'])->assertNoContent();

    $deleted = User::onlyTrashed()->orderBy('id')->get();
    expect($deleted->pluck('id')->all())->toBe([$this->user->id, $second->id])
        ->and($deleted->pluck('email')->all())->toBe(["deleted-{$this->user->id}", "deleted-{$second->id}"]);

    foreach ($deleted as $user) {
        $this->postJson('/api/auth/register', [
            'name' => 'Taker', 'email' => $user->email, 'password' => 'secret789', 'password_confirmation' => 'secret789',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }
    expect(User::withTrashed()->count())->toBe(2);
});

it("ends the deleted account's session and remember cookie", function () {
    $other = User::factory()->create();
    $id = $this->user->id;
    $sessionCookie = config('session.cookie');
    $recaller = Auth::guard('web')->getRecallerName();

    $login = $this->postJson('/api/auth/login', [
        'email' => 'sam@example.com', 'password' => 'secret123', 'remember' => true,
    ])->assertOk();
    $sessionId = accountCurrentSessionId($login);
    $rememberCookie = $login->getCookie($recaller);
    expect($rememberCookie)->not->toBeNull();
    $remember = (string) $rememberCookie->getValue();
    $oldToken = (string) $this->user->fresh()->remember_token;

    // Before the delete each of them signs the player in.
    accountFreshMe([$sessionCookie => $sessionId])->assertOk()->assertJsonPath('user.id', $id);
    accountFreshMe([$recaller => $remember])->assertOk()->assertJsonPath('user.id', $id);
    accountFreshMe([$sessionCookie => accountLoggedInSession($id)])->assertOk()->assertJsonPath('user.id', $id);

    $this->actingAs($this->user);
    $this->deleteJson('/api/account', ['current_password' => 'secret123'])->assertNoContent();

    $guest = accountFreshMe();
    $guest->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
    foreach ([
        'old session' => [$sessionCookie => $sessionId],
        'old remember cookie' => [$recaller => $remember],
        'a session that survived' => [$sessionCookie => accountLoggedInSession($id)],
    ] as $case => $cookies) {
        $response = accountFreshMe($cookies);
        expect($response->status())->toBe($guest->status(), $case)
            ->and($response->json())->toBe($guest->json(), $case);
    }
    expect(Auth::guard('web')->getProvider()->retrieveByToken($id, $oldToken))->toBeNull();

    // The same forged session still signs a live player in: the 401 above comes from the deleted account.
    accountFreshMe([$sessionCookie => accountLoggedInSession($other->id)])->assertOk()->assertJsonPath('user.id', $other->id);
});

it('answers the old email and password at login like unknown credentials', function () {
    $this->deleteJson('/api/account', ['current_password' => 'secret123'])->assertNoContent();

    $old = $this->postJson('/api/auth/login', ['email' => 'sam@example.com', 'password' => 'secret123']);
    $unknown = $this->postJson('/api/auth/login', ['email' => 'nobody@example.com', 'password' => 'secret123']);

    $old->assertUnprocessable()->assertJsonValidationErrors('email');
    expect($old->status())->toBe($unknown->status())
        ->and($old->json())->toBe($unknown->json());
});

it('registers the old email again as a new account', function () {
    $other = User::factory()->create(['name' => 'Other Player']);
    $oldId = $this->user->id;
    $duel = accountDuel($this->user, $other, $this->user);
    LeaderboardEntry::query()->create([
        'board' => Board::AllTime, 'period_key' => 'all', 'user_id' => $oldId, 'score' => 50, 'plays' => 1,
    ]);
    WordSuggestion::query()->create([
        'user_id' => $oldId, 'round_id' => $duel->roundSet->rounds()->firstOrFail()->id, 'word' => 'XY',
    ]);

    $this->deleteJson('/api/account', ['current_password' => 'secret123'])->assertNoContent();

    $newId = $this->postJson('/api/auth/register', [
        'name' => 'Sam Keeper', 'email' => 'sam@example.com', 'password' => 'secret123', 'password_confirmation' => 'secret123',
    ])->assertCreated()->assertJsonPath('user.email', 'sam@example.com')->json('user.id');

    expect($newId)->not->toBe($oldId)
        ->and(User::query()->findOrFail($newId)->email)->toBe('sam@example.com')
        ->and(Play::query()->where('user_id', $newId)->count())->toBe(0)
        ->and(Duel::query()->where('challenger_id', $newId)->orWhere('opponent_id', $newId)->orWhere('winner_id', $newId)->count())->toBe(0)
        ->and(LeaderboardEntry::query()->where('user_id', $newId)->count())->toBe(0)
        ->and(WordSuggestion::query()->where('user_id', $newId)->count())->toBe(0)
        ->and(User::withTrashed()->findOrFail($oldId)->trashed())->toBeTrue()
        ->and(Duel::query()->findOrFail($duel->id)->challenger_id)->toBe($oldId);
});

it('answers 401 and writes nothing back when the account was deleted after the request signed in', function (string $method, string $uri, array $body) {
    $id = $this->user->id;
    // The guard keeps the model loaded before the delete: a request that passed auth before the delete committed.
    app(AccountDeleter::class)->delete($this->user);

    $this->json($method, $uri, $body)->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);

    $row = DB::table('users')->where('id', $id)->sole();
    expect($row->name)->toBe('Deleted player')
        ->and($row->email)->toBe("deleted-{$id}")
        ->and($row->password)->toBe('')
        ->and($row->remember_token)->toBeNull()
        ->and($row->email_verified_at)->toBeNull()
        ->and($row->deleted_at)->not->toBeNull()
        ->and(DB::table('sessions')->where('user_id', $id)->exists())->toBeFalse();
})->with([
    'name' => ['PUT', '/api/account/name', ['name' => 'Sam Again']],
    'email' => ['PUT', '/api/account/email', ['email' => 'sam.again@example.com', 'current_password' => 'secret123']],
    'password' => ['PUT', '/api/account/password', [
        'current_password' => 'secret123', 'password' => 'newsecret456', 'password_confirmation' => 'newsecret456',
    ]],
    'log out other devices' => ['POST', '/api/account/logout-other-devices', []],
]);

it('refuses to delete with a wrong current password and changes nothing', function () {
    $other = User::factory()->create();
    $duel = accountDuel($this->user, $other, $this->user);
    $seeded = accountSeedSession($this->user);
    $row = DB::table('users')->where('id', $this->user->id)->sole();
    $scores = accountDuelScores($duel);
    $answers = accountDuelAnswers($duel, $this->user);

    $this->deleteJson('/api/account', ['current_password' => 'wrong'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('current_password');

    expect(DB::table('users')->where('id', $this->user->id)->sole())->toEqual($row)
        ->and($row->deleted_at)->toBeNull()
        ->and(User::query()->find($this->user->id))->not->toBeNull()
        ->and(DB::table('sessions')->where('id', $seeded)->value('user_id'))->toEqual($this->user->id)
        ->and(accountDuelScores($duel))->toBe($scores)
        ->and(accountDuelAnswers($duel, $this->user))->toBe($answers);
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
