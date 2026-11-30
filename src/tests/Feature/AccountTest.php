<?php

use App\Enums\Board;
use App\Enums\DuelStatus;
use App\Enums\Game;
use App\Enums\IdentityProvider;
use App\Models\ContentReport;
use App\Models\Duel;
use App\Models\LeaderboardEntry;
use App\Models\Play;
use App\Models\Puzzle;
use App\Models\RoundSet;
use App\Models\User;
use App\Models\UserIdentity;
use App\Models\WordSuggestion;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;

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

/**
 * Calls GET /api/auth/me with nothing but the remember cookie: no session data (the test's session store is shared
 * between requests), no session cookie, no cached user.
 */
function accountMeByRecaller(string $recaller): TestResponse
{
    app('auth')->forgetGuards();
    app('session')->driver()->flush();

    return test()->withCredentials()
        ->withCookie(Auth::guard('web')->getRecallerName(), $recaller)
        ->getJson('/api/auth/me');
}

/** The profile Google hands over after a round trip (no live call: Socialite is faked with it). */
function accountGoogleProfile(string $sub, string $email = 'gina@example.com'): GoogleUser
{
    return (new GoogleUser)->map(['id' => $sub, 'name' => 'Gina Google', 'email' => $email])
        ->setRaw(['sub' => $sub, 'email' => $email, 'email_verified' => true]);
}

/** Links a Google account (its sub) to the player. */
function accountLinkGoogle(User $user, string $sub): UserIdentity
{
    return UserIdentity::query()->create([
        'user_id' => $user->id, 'provider' => IdentityProvider::Google, 'provider_user_id' => $sub,
    ]);
}

/** A player who signed up with Google: no password, one linked Google identity. */
function accountGoogleOnly(string $sub, string $email): User
{
    $user = User::factory()->withoutPassword()->create(['name' => 'Gina Google', 'email' => $email]);
    accountLinkGoogle($user, $sub);

    return $user;
}

/** Signs the Google-only player in through the Google callback as a guest; returns the remember cookie it set. */
function accountGoogleRecaller(): string
{
    app('auth')->forgetGuards();
    Socialite::fake('google', accountGoogleProfile('sub-gina'));

    $response = test()->get('/auth/google/callback?state=e2e&code=e2e')->assertRedirect('/');
    $cookie = $response->getCookie(Auth::guard('web')->getRecallerName());
    expect($cookie)->not->toBeNull();

    return (string) $cookie->getValue();
}

/** The Google callback of the confirm or link round trip for the signed-in player: Google answers with this sub. */
function accountConfirmWithGoogle(string $sub): TestResponse
{
    Socialite::fake('google', accountGoogleProfile($sub));

    return test()->get('/auth/google/callback?state=e2e&code=e2e');
}

// Name

it('changes the name', function (string $name) {
    $this->putJson('/api/account/name', ['name' => $name])
        ->assertOk()
        ->assertJsonPath('user.id', $this->user->id)
        ->assertJsonPath('user.name', $name);

    expect($this->user->fresh()->name)->toBe($name);
})->with(['one character' => 'S', 'twenty characters' => '12345678901234567890']);

it('answers a name change with only id, name, email and has_password', function () {
    $response = $this->putJson('/api/account/name', ['name' => 'New Name'])->assertOk();

    expect(array_keys($response->json('user')))->toBe(['id', 'name', 'email', 'has_password'])
        ->and(array_keys($response->json()))->toBe(['user'])
        ->and($response->json('user.has_password'))->toBeTrue();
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
        ->and(RoundSet::query()->whereKey($mySet)->exists())->toBeFalse();

    $this->postJson('/api/auth/login', ['email' => 'sam@example.com', 'password' => 'secret123'])
        ->assertUnprocessable();

    $this->actingAs($other);
    $names = array_column($this->getJson('/api/leaderboard')->assertOk()->json('data'), 'name');
    expect($names)->not->toContain('Sam Keeper');
});

it('deletes the linked Google identities with the account', function () {
    accountLinkGoogle($this->user, 'sub-sam');
    $other = accountGoogleOnly('sub-other', 'other@example.com');

    $this->deleteJson('/api/account', ['current_password' => 'secret123'])->assertNoContent();

    expect(User::query()->find($this->user->id))->toBeNull()
        ->and(UserIdentity::query()->where('user_id', $this->user->id)->count())->toBe(0)
        ->and(UserIdentity::query()->pluck('user_id')->all())->toBe([$other->id]);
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
    ['GET', '/api/account/google'],
    ['POST', '/api/account/google-link'],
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

// A player without a password (Google only): a Google confirmation takes the place of the current password.

describe('a player without a password', function () {
    beforeEach(function () {
        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-secret-value',
            'services.google.redirect' => '/auth/google/callback',
            // A call that reaches Google's servers fails loudly ("Mock queue is empty") instead of going out.
            'services.google.guzzle' => ['handler' => HandlerStack::create(new MockHandler([]))],
        ]);

        $this->google = accountGoogleOnly('sub-gina', 'gina@example.com');
        $this->actingAs($this->google);
    });

    it('refuses the email change, a new password and the deletion without a Google confirmation', function () {
        $responses = [
            $this->putJson('/api/account/email', ['email' => 'new@example.com']),
            $this->putJson('/api/account/password', ['password' => 'newsecret456', 'password_confirmation' => 'newsecret456']),
            $this->deleteJson('/api/account'),
        ];

        foreach ($responses as $response) {
            $response->assertUnprocessable()
                ->assertJsonValidationErrors(['current_password' => 'Confirm with Google first.']);
        }
        $fresh = $this->google->fresh();
        expect($fresh)->not->toBeNull()
            ->and($fresh->email)->toBe('gina@example.com')
            ->and($fresh->password)->toBeNull()
            ->and(UserIdentity::query()->where('user_id', $this->google->id)->count())->toBe(1);
    });

    it('confirms with Google and keeps the confirmation in the session', function () {
        $this->freezeTime();

        accountConfirmWithGoogle('sub-gina')
            ->assertRedirect('/account?google=confirmed')
            ->assertSessionHas('auth.google_confirmed', ['user_id' => $this->google->id, 'at' => now()->timestamp]);

        $this->assertAuthenticatedAs($this->google, 'web');
        expect(User::query()->count())->toBe(2)
            ->and(UserIdentity::query()->count())->toBe(1);
    });

    it('changes the email after a Google confirmation', function () {
        accountConfirmWithGoogle('sub-gina')->assertRedirect('/account?google=confirmed');

        $response = $this->putJson('/api/account/email', ['email' => 'new@example.com'])
            ->assertOk()
            ->assertJsonPath('user.id', $this->google->id)
            ->assertJsonPath('user.email', 'new@example.com')
            ->assertJsonPath('user.has_password', false);

        expect($response->getContent())->not->toContain('sub-gina');
        $fresh = $this->google->fresh();
        expect($fresh->email)->toBe('new@example.com')
            ->and($fresh->email_verified_at)->toBeNull();
    });

    it('sets a first password after a Google confirmation, and the password then logs in', function () {
        accountConfirmWithGoogle('sub-gina')->assertRedirect('/account?google=confirmed');

        $this->putJson('/api/account/password', ['password' => 'newsecret456', 'password_confirmation' => 'newsecret456'])
            ->assertOk()
            ->assertJsonPath('user.id', $this->google->id)
            ->assertJsonPath('user.has_password', true);

        expect($this->google->fresh()->password)->not->toBeNull();
        $this->postJson('/api/auth/login', ['email' => 'gina@example.com', 'password' => 'newsecret456'])
            ->assertOk()
            ->assertJsonPath('user.id', $this->google->id);
    });

    it('deletes the account and its Google identity after a Google confirmation', function () {
        accountConfirmWithGoogle('sub-gina')->assertRedirect('/account?google=confirmed');

        $this->deleteJson('/api/account')->assertNoContent();

        expect(User::query()->find($this->google->id))->toBeNull()
            ->and(UserIdentity::query()->where('user_id', $this->google->id)->count())->toBe(0);
    });

    it('accepts a confirmation 299 seconds after it was made', function () {
        $this->freezeTime();
        accountConfirmWithGoogle('sub-gina')->assertRedirect('/account?google=confirmed');

        $this->travel(299)->seconds();

        $this->putJson('/api/account/email', ['email' => 'new@example.com'])->assertOk();
        expect($this->google->fresh()->email)->toBe('new@example.com');
    });

    it('refuses a confirmation 301 seconds after it was made', function () {
        $this->freezeTime();
        accountConfirmWithGoogle('sub-gina')->assertRedirect('/account?google=confirmed');

        $this->travel(301)->seconds();

        $this->putJson('/api/account/email', ['email' => 'new@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password' => 'Confirm with Google first.']);
        expect($this->google->fresh()->email)->toBe('gina@example.com');
    });

    it('refuses a confirmation made for another player', function () {
        $other = accountGoogleOnly('sub-other', 'other@example.com');
        $this->withSession(['auth.google_confirmed' => ['user_id' => $other->id, 'at' => now()->timestamp]]);

        $this->putJson('/api/account/email', ['email' => 'new@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password' => 'Confirm with Google first.']);
        expect($this->google->fresh()->email)->toBe('gina@example.com');
    });

    it('refuses a Google account that is not linked to the player', function (string $sub) {
        accountGoogleOnly('sub-other', 'other@example.com');

        accountConfirmWithGoogle($sub)
            ->assertRedirect('/account?google=mismatch')
            ->assertSessionMissing('auth.google_confirmed');

        $this->assertAuthenticatedAs($this->google, 'web');
        expect(User::query()->count())->toBe(3)
            ->and(UserIdentity::query()->where('user_id', $this->google->id)->pluck('provider_user_id')->all())
            ->toBe(['sub-gina'])
            ->and(UserIdentity::query()->count())->toBe(2);

        $this->putJson('/api/account/email', ['email' => 'new@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password' => 'Confirm with Google first.']);
        expect($this->google->fresh()->email)->toBe('gina@example.com');
    })->with([
        'linked to another player' => 'sub-other',
        'linked to nobody' => 'sub-unknown',
    ]);

    it('stores no confirmation when the player cancels on Google', function () {
        Socialite::fake('google', accountGoogleProfile('sub-gina'));

        $this->get('/auth/google/callback?error=access_denied&state=e2e')
            ->assertRedirect('/account?google=cancelled')
            ->assertSessionMissing('auth.google_confirmed');

        $this->assertAuthenticatedAs($this->google, 'web');
    });

    it('stores no confirmation when the state check fails', function () {
        $this->get('/auth/google/redirect')->assertRedirect();

        $this->get('/auth/google/callback?state=wrong&code=c')
            ->assertRedirect('/account?google=failed')
            ->assertSessionMissing('auth.google_confirmed');

        $this->assertAuthenticatedAs($this->google, 'web');
    });

    it('refuses a fresh confirmation once the Google keys are unset', function (string $key, ?string $value) {
        accountConfirmWithGoogle('sub-gina')->assertRedirect('/account?google=confirmed');
        config([$key => $value]);

        $this->putJson('/api/account/email', ['email' => 'new@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password' => 'Confirm with Google first.']);
        expect($this->google->fresh()->email)->toBe('gina@example.com');
    })->with([
        'client id unset' => ['services.google.client_id', null],
        'client secret empty' => ['services.google.client_secret', ''],
    ]);

    it('marks no Google confirmation for a player with a password: it would unlock nothing', function () {
        accountLinkGoogle($this->user, 'sub-sam');
        $this->actingAs($this->user);

        accountConfirmWithGoogle('sub-sam')
            ->assertRedirect('/account?google=not_needed')
            ->assertSessionMissing('auth.google_confirmed');

        $this->assertAuthenticatedAs($this->user, 'web');
    });

    it('still asks a player with a password for it, even with a Google confirmation in the session', function () {
        accountLinkGoogle($this->user, 'sub-sam');
        $this->actingAs($this->user);
        $this->withSession(['auth.google_confirmed' => ['user_id' => $this->user->id, 'at' => now()->timestamp]]);

        $this->putJson('/api/account/email', ['email' => 'new@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_password');
        expect($this->user->fresh()->email)->toBe('sam@example.com');

        $this->putJson('/api/account/email', ['email' => 'new@example.com', 'current_password' => 'secret123'])
            ->assertOk();
        expect($this->user->fresh()->email)->toBe('new@example.com');
    });

    it('ends the remember cookie of a Google sign-in when the player logs out the other devices', function () {
        $recaller = accountGoogleRecaller();
        accountMeByRecaller($recaller)->assertOk()->assertJsonPath('user.id', $this->google->id);

        // Another device, without that cookie.
        $this->defaultCookies = [];
        $this->withCredentials = false;
        app('session')->driver()->flush();
        $this->actingAs($this->google);
        $this->postJson('/api/account/logout-other-devices')->assertOk();

        accountMeByRecaller($recaller)->assertUnauthorized();
    });

    it('ends the remember cookie of a Google sign-in when the player sets a first password', function () {
        $recaller = accountGoogleRecaller();
        accountMeByRecaller($recaller)->assertOk()->assertJsonPath('user.id', $this->google->id);

        // Another device, without that cookie.
        $this->defaultCookies = [];
        $this->withCredentials = false;
        app('session')->driver()->flush();
        $this->actingAs($this->google);
        accountConfirmWithGoogle('sub-gina')->assertRedirect('/account?google=confirmed');
        $this->putJson('/api/account/password', ['password' => 'newsecret456', 'password_confirmation' => 'newsecret456'])
            ->assertOk();

        accountMeByRecaller($recaller)->assertUnauthorized();
    });
});

// Linking Google to a signed-in account (from /account): only with the current password, never by email.

describe('linking Google', function () {
    beforeEach(function () {
        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-secret-value',
            'services.google.redirect' => '/auth/google/callback',
            // A call that reaches Google's servers fails loudly ("Mock queue is empty") instead of going out.
            'services.google.guzzle' => ['handler' => HandlerStack::create(new MockHandler([]))],
        ]);
    });

    it('tells whether the account has a Google sign-in', function () {
        $this->getJson('/api/account/google')->assertOk()->assertExactJson(['linked' => false]);

        accountLinkGoogle($this->user, 'sub-sam');

        $response = $this->getJson('/api/account/google')->assertOk()->assertExactJson(['linked' => true]);
        expect($response->getContent())->not->toContain('sub-sam');
    });

    it('answers 404 on the link request when a Google key is unset', function (string $key, ?string $value) {
        config([$key => $value]);

        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])
            ->assertNotFound()
            ->assertSessionMissing('auth.google_link');
    })->with([
        'client id unset' => ['services.google.client_id', null],
        'client secret empty' => ['services.google.client_secret', ''],
    ]);

    it('refuses the link request without the right current password', function (array $body) {
        $this->postJson('/api/account/google-link', $body)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_password')
            ->assertSessionMissing('auth.google_link');
    })->with([
        'wrong' => [['current_password' => 'wrong']],
        'missing' => [[]],
    ]);

    it('refuses the link request of an account that already has Google', function () {
        $google = accountGoogleOnly('sub-gina', 'gina@example.com');
        $this->actingAs($google);
        $this->postJson('/api/account/google-link', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['google' => 'This account is already linked to Google.'])
            ->assertSessionMissing('auth.google_link');

        accountLinkGoogle($this->user, 'sub-sam');
        $this->actingAs($this->user);
        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['google' => 'This account is already linked to Google.'])
            ->assertSessionMissing('auth.google_link');
    });

    it('refuses the link request of an account with neither a password nor Google', function () {
        $this->actingAs(User::factory()->withoutPassword()->create());

        $this->postJson('/api/account/google-link', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_password')
            ->assertSessionMissing('auth.google_link');
    });

    it('keeps the link intent in the session after the right current password', function () {
        $this->freezeTime();

        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])
            ->assertNoContent()
            ->assertSessionHas('auth.google_link', ['user_id' => $this->user->id, 'at' => now()->timestamp]);
    });

    it('links the Google account after the round trip, and Google then signs in to the account', function () {
        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])->assertNoContent();

        accountConfirmWithGoogle('sub-new')
            ->assertRedirect('/account?google=linked')
            ->assertSessionMissing('auth.google_link');

        $this->assertAuthenticatedAs($this->user, 'web');
        $identity = UserIdentity::query()->sole();
        $fresh = $this->user->fresh();
        expect($identity->user_id)->toBe($this->user->id)
            ->and($identity->provider)->toBe(IdentityProvider::Google)
            ->and($identity->provider_user_id)->toBe('sub-new')
            ->and(User::query()->count())->toBe(1)
            ->and($fresh->email)->toBe('sam@example.com')
            ->and(Hash::check('secret123', (string) $fresh->password))->toBeTrue();
        $this->getJson('/api/account/google')->assertExactJson(['linked' => true]);

        $this->postJson('/api/auth/logout')->assertNoContent();
        app('auth')->forgetGuards();
        accountConfirmWithGoogle('sub-new')->assertRedirect('/');
        $this->assertAuthenticatedAs($this->user, 'web');
    });

    it('refuses a Google account that belongs to another player', function () {
        $other = accountGoogleOnly('sub-other', 'other@example.com');
        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])->assertNoContent();

        accountConfirmWithGoogle('sub-other')
            ->assertRedirect('/account?google=taken')
            ->assertSessionMissing('auth.google_link');

        $this->assertAuthenticatedAs($this->user, 'web');
        expect(UserIdentity::query()->sole()->user_id)->toBe($other->id)
            ->and(User::query()->count())->toBe(2);
    });

    it('links nothing when the account got a Google sign-in during the round trip', function () {
        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])->assertNoContent();
        accountLinkGoogle($this->user, 'sub-first');

        accountConfirmWithGoogle('sub-second')
            ->assertRedirect('/account?google=already_linked')
            ->assertSessionMissing('auth.google_link');

        expect(UserIdentity::query()->pluck('provider_user_id')->all())->toBe(['sub-first']);
    });

    it('links nothing when the player cancels on Google, and keeps the link intent', function () {
        $this->freezeTime();
        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])->assertNoContent();

        $this->get('/auth/google/callback?error=access_denied&state=e2e')
            ->assertRedirect('/account?google=link_cancelled')
            ->assertSessionHas('auth.google_link', ['user_id' => $this->user->id, 'at' => now()->timestamp]);

        expect(UserIdentity::query()->count())->toBe(0);
    });

    it('links nothing when the state check fails, and keeps the link intent', function () {
        $this->freezeTime();
        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])->assertNoContent();

        $this->get('/auth/google/callback?state=wrong&code=c')
            ->assertRedirect('/account?google=link_failed')
            ->assertSessionHas('auth.google_link', ['user_id' => $this->user->id, 'at' => now()->timestamp]);

        expect(UserIdentity::query()->count())->toBe(0);
    });

    it('links nothing for a Google profile without a sub', function () {
        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])->assertNoContent();

        accountConfirmWithGoogle('')
            ->assertRedirect('/account?google=link_failed')
            ->assertSessionMissing('auth.google_link');

        expect(UserIdentity::query()->count())->toBe(0);
    });

    it('answers link_expired for a link intent older than 300 seconds, forgets it and links nothing', function () {
        $this->freezeTime();
        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])->assertNoContent();

        $this->travel(301)->seconds();

        accountConfirmWithGoogle('sub-new')
            ->assertRedirect('/account?google=link_expired')
            ->assertSessionMissing('auth.google_link')
            ->assertSessionMissing('auth.google_confirmed');
        expect(UserIdentity::query()->count())->toBe(0)
            ->and(User::query()->count())->toBe(1);
        $this->assertAuthenticatedAs($this->user, 'web');

        // Forgotten: the next round trip is no link and no expired link either.
        accountConfirmWithGoogle('sub-new')->assertRedirect('/account?google=not_needed');
    });

    it('answers link_expired to a cancel on Google after the link intent expired', function () {
        $this->freezeTime();
        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])->assertNoContent();

        $this->travel(301)->seconds();

        $this->get('/auth/google/callback?error=access_denied&state=e2e')
            ->assertRedirect('/account?google=link_expired')
            ->assertSessionMissing('auth.google_link');
        expect(UserIdentity::query()->count())->toBe(0);
    });

    it('accepts a link intent 300 seconds after it was made', function () {
        $this->freezeTime();
        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])->assertNoContent();

        $this->travel(300)->seconds();

        accountConfirmWithGoogle('sub-new')->assertRedirect('/account?google=linked');
        expect(UserIdentity::query()->sole()->user_id)->toBe($this->user->id);
    });

    // Anyone can send the signed-in player to the callback (a cross-site link): only a callback past the state check
    // uses the intent up, so such a request never turns the player's real return into a confirmation.
    it('still links on the real return after a forged cancel or error, or a callback that failed the state check', function (string $forged, string $code) {
        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])->assertNoContent();
        $this->get('/auth/google/callback?'.$forged)->assertRedirect('/account?google='.$code);

        accountConfirmWithGoogle('sub-new')
            ->assertRedirect('/account?google=linked')
            ->assertSessionMissing('auth.google_link');

        expect(UserIdentity::query()->sole()->user_id)->toBe($this->user->id);
    })->with([
        'cancel' => ['error=access_denied', 'link_cancelled'],
        'other error' => ['error=x', 'link_failed'],
        'bad state' => ['state=forged&code=c', 'link_failed'],
    ]);

    it('lets a link intent kept by a cancel expire after 300 seconds', function () {
        $this->freezeTime();
        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])->assertNoContent();
        $this->get('/auth/google/callback?error=access_denied&state=e2e')->assertRedirect('/account?google=link_cancelled');

        $this->travel(301)->seconds();

        accountConfirmWithGoogle('sub-new')
            ->assertRedirect('/account?google=link_expired')
            ->assertSessionMissing('auth.google_link');
        expect(UserIdentity::query()->count())->toBe(0);
    });

    it('uses the link intent up on the first callback past the state check', function (string $sub, string $code) {
        if ($code === 'taken') {
            accountGoogleOnly('sub-other', 'other@example.com');
        }
        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])->assertNoContent();
        accountConfirmWithGoogle($sub)->assertRedirect('/account?google='.$code)->assertSessionMissing('auth.google_link');

        // The next round trip is no link: a player with a password needs no Google confirmation.
        accountConfirmWithGoogle('sub-again')->assertRedirect('/account?google=not_needed');

        expect(UserIdentity::query()->where('user_id', $this->user->id)->pluck('provider_user_id')->all())
            ->toBe($code === 'linked' ? ['sub-new'] : []);
    })->with([
        'linked' => ['sub-new', 'linked'],
        'taken' => ['sub-other', 'taken'],
        'no sub' => ['', 'link_failed'],
    ]);

    // The account row lock keeps two link callbacks of one player apart, so these clashes only come from a row
    // written past it; the insert then fails on a real unique index and the index name picks the code.
    it('maps a clash on the one-Google-per-account index to already_linked and one on the sub to taken', function (string $clash, string $code) {
        $other = User::factory()->create();
        $inserted = false;
        UserIdentity::creating(function (UserIdentity $identity) use (&$inserted, $clash, $other): void {
            if ($inserted) {
                return;
            }
            $inserted = true;
            DB::table('user_identities')->insert([
                'user_id' => $clash === 'account' ? $identity->user_id : $other->id,
                'provider' => 'google',
                'provider_user_id' => $clash === 'account' ? 'sub-racer' : $identity->provider_user_id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])->assertNoContent();

        accountConfirmWithGoogle('sub-new')
            ->assertRedirect('/account?google='.$code)
            ->assertSessionMissing('auth.google_link');

        expect($inserted)->toBeTrue()
            ->and(UserIdentity::query()->where('user_id', $this->user->id)->where('provider_user_id', 'sub-new')->exists())->toBeFalse();
        $this->assertAuthenticatedAs($this->user, 'web');
    })->with([
        'same account, other sub' => ['account', 'already_linked'],
        'same sub, other account' => ['sub', 'taken'],
    ]);

    it('never links from the session alone', function () {
        accountConfirmWithGoogle('sub-new')->assertRedirect('/account?google=not_needed');

        expect(UserIdentity::query()->count())->toBe(0);
    });

    it('never links on a link intent made for another player', function () {
        $other = User::factory()->create();
        $this->withSession(['auth.google_link' => ['user_id' => $other->id, 'at' => now()->timestamp]]);

        accountConfirmWithGoogle('sub-new')
            ->assertRedirect('/account?google=not_needed')
            ->assertSessionMissing('auth.google_link');

        expect(UserIdentity::query()->count())->toBe(0);
    });

    it('ignores an expired link intent made for another player', function () {
        $this->freezeTime();
        $other = User::factory()->create();
        $this->withSession(['auth.google_link' => ['user_id' => $other->id, 'at' => now()->timestamp - 301]]);

        accountConfirmWithGoogle('sub-new')
            ->assertRedirect('/account?google=not_needed')
            ->assertSessionMissing('auth.google_link');

        expect(UserIdentity::query()->count())->toBe(0);
    });

    it('counts the link requests with the password guesses of the other endpoints', function () {
        foreach (range(1, 3) as $_) {
            $this->putJson('/api/account/email', ['email' => 'new@example.com', 'current_password' => 'wrong'])->assertUnprocessable();
        }
        foreach (range(1, 2) as $_) {
            $this->postJson('/api/account/google-link', ['current_password' => 'wrong'])->assertUnprocessable();
        }

        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])
            ->assertTooManyRequests()
            ->assertSessionMissing('auth.google_link');
    });
});
