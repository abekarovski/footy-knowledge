<?php

use App\Auth\E2eGoogleProvider;
use App\Enums\IdentityProvider;
use App\Enums\RoundSetKind;
use App\Models\Play;
use App\Models\RoundSet;
use App\Models\User;
use App\Models\UserIdentity;
use App\Providers\AppServiceProvider;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as SocialiteUser;

// Google is never called: the success paths use Socialite::fake, the state checks run before any HTTP call, and
// Socialite's own Guzzle client gets an empty mock queue, so a test that would reach the network fails loudly.

beforeEach(function () {
    // Sanctum treats requests from local-footy-knowledge.com as the SPA (session + CSRF).
    $this->withHeader('Referer', 'https://local-footy-knowledge.com');
    config([
        'services.google.client_id' => 'test-client-id',
        'services.google.client_secret' => 'test-secret-value',
        'services.google.redirect' => '/auth/google/callback',
        'services.google.guzzle' => ['handler' => HandlerStack::create(new MockHandler([]))],
    ]);
});

/** A Google profile as Socialite's Google driver maps it (email_verified only in the raw claims). */
function googleAuthProfile(string $sub, string $email, ?string $name = 'Gary Lineker', mixed $verified = true): SocialiteUser
{
    $raw = ['sub' => $sub, 'email' => $email, 'name' => $name];
    if ($verified !== null) {
        $raw['email_verified'] = $verified;
    }

    return (new SocialiteUser)->setRaw($raw)->map(['id' => $sub, 'name' => $name, 'email' => $email]);
}

function googleAuthFake(string $sub, string $email, ?string $name = 'Gary Lineker', mixed $verified = true): void
{
    Socialite::fake('google', googleAuthProfile($sub, $email, $name, $verified));
}

function googleAuthCallback(string $query = 'state=s&code=c'): TestResponse
{
    return test()->get('/auth/google/callback?'.$query);
}

function googleAuthLink(User $user, string $sub): UserIdentity
{
    return UserIdentity::query()->create(['user_id' => $user->id, 'provider' => IdentityProvider::Google, 'provider_user_id' => $sub]);
}

/** A fresh browser that kept only the given cookie: no session, no cached guard user. */
function googleAuthMeWithOnly(string $name, string $value): TestResponse
{
    app('auth')->forgetGuards();
    app('session')->driver()->flush();

    return test()->withCredentials()->withCookie($name, $value)->getJson('/api/auth/me');
}

function googleAuthRecaller(TestResponse $response): string
{
    $cookie = $response->getCookie(Auth::guard('web')->getRecallerName());
    expect($cookie)->not->toBeNull();

    return (string) $cookie->getValue();
}

// Redirect

it('redirects to Google with the client id, the openid email profile scopes and a state', function () {
    $location = (string) $this->get('/auth/google/redirect')->assertRedirect()->headers->get('Location');

    $url = parse_url($location);
    parse_str($url['query'] ?? '', $query);
    expect($url['scheme'].'://'.$url['host'].$url['path'])->toBe('https://accounts.google.com/o/oauth2/auth')
        ->and($query['client_id'])->toBe('test-client-id')
        ->and(explode(' ', $query['scope']))->toEqualCanonicalizing(['openid', 'profile', 'email'])
        ->and($query['state'])->not->toBeEmpty()->toBe(session('state'))
        ->and($query['redirect_uri'])->toBe('https://local-footy-knowledge.com/auth/google/callback')
        ->and($query)->not->toHaveKey('prompt');
});

it('makes Google ask a signed-in player to pick the account and approve, for a confirmation and for a link', function (bool $linking) {
    if ($linking) {
        $user = User::factory()->create(['password' => 'secret123']);
        $this->actingAs($user, 'web');
        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])->assertNoContent();
    } else {
        $user = User::factory()->withoutPassword()->create();
        googleAuthLink($user, 'sub-only');
        $this->actingAs($user, 'web');
    }

    $location = (string) $this->get('/auth/google/redirect')->assertRedirect()->headers->get('Location');

    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    expect($location)->toContain('prompt=select_account+consent')
        ->and($query['prompt'])->toBe('select_account consent')
        ->and($query['client_id'])->toBe('test-client-id')
        ->and($query['state'])->not->toBeEmpty()->toBe(session('state'))
        ->and($query)->not->toHaveKey('claims')
        ->and($query)->not->toHaveKey('max_age');
})->with(['confirm' => false, 'link' => true]);

it('sends a password player without a fresh link intent straight back to /account, without Google', function (?int $age) {
    $this->freezeTime();
    $user = User::factory()->create(['password' => 'secret123']);
    $this->actingAs($user, 'web');
    if ($age !== null) {
        $this->withSession(['auth.google_link' => ['user_id' => $user->id, 'at' => now()->timestamp - $age]]);
    }

    $this->get('/auth/google/redirect')
        ->assertRedirect('/account?google=not_needed')
        ->assertSessionMissing('state')
        ->assertSessionMissing('auth.google_confirmed');
})->with(['no intent' => null, 'expired intent' => 301]);

it('sends a password player with a link intent of another player straight back to /account', function () {
    $user = User::factory()->create(['password' => 'secret123']);
    $other = User::factory()->create();
    $this->actingAs($user, 'web');
    $this->withSession(['auth.google_link' => ['user_id' => $other->id, 'at' => now()->timestamp]]);

    $this->get('/auth/google/redirect')->assertRedirect('/account?google=not_needed')->assertSessionMissing('state');
});

// Callback: sign in and sign up

it('creates a Google-only account for a new sub and a new verified email, links it and signs in', function () {
    googleAuthFake('sub-new', 'new@example.com', 'Gary Lineker');

    googleAuthCallback()->assertRedirect('/');

    $user = User::query()->sole();
    $identity = UserIdentity::query()->sole();
    expect($user->email)->toBe('new@example.com')
        ->and($user->name)->toBe('Gary Lineker')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(DB::table('users')->where('id', $user->id)->value('password'))->toBeNull()
        ->and($identity->user_id)->toBe($user->id)
        ->and($identity->provider)->toBe(IdentityProvider::Google)
        ->and($identity->provider_user_id)->toBe('sub-new');

    $this->assertAuthenticatedAs($user, 'web');
    $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.id', $user->id)->assertJsonPath('user.has_password', false);
});

it('signs a known sub in to the linked account although the Google email changed', function () {
    $user = User::factory()->withoutPassword()->create(['email' => 'old@example.com']);
    googleAuthLink($user, 'sub-1');
    googleAuthFake('sub-1', 'changed@example.com');

    googleAuthCallback()->assertRedirect('/');

    expect(User::query()->count())->toBe(1)
        ->and(UserIdentity::query()->count())->toBe(1)
        ->and($user->fresh()->email)->toBe('old@example.com');
    $this->assertAuthenticatedAs($user, 'web');
});

it('refuses a verified Google email that belongs to a password account and links nothing', function (string $googleEmail) {
    $user = User::factory()->create(['email' => 'sam@example.com', 'password' => 'secret123']);
    googleAuthFake('sub-2', $googleEmail);

    googleAuthCallback()->assertRedirect('/login?error=google_email_taken');

    expect(User::query()->pluck('id')->all())->toBe([$user->id])
        ->and(UserIdentity::query()->count())->toBe(0)
        ->and(Hash::check('secret123', (string) $user->fresh()->password))->toBeTrue();
    $this->assertGuest('web');
    $this->getJson('/api/auth/me')->assertUnauthorized();
})->with(['same case' => 'sam@example.com', 'other case' => 'Sam@Example.com']);

it('refuses a second Google account with the email of an account that has one', function () {
    $user = User::factory()->withoutPassword()->create(['email' => 'g@example.com']);
    googleAuthLink($user, 'sub-old');
    googleAuthFake('sub-new', 'g@example.com');

    googleAuthCallback()->assertRedirect('/login?error=google_email_taken');

    expect(User::query()->pluck('id')->all())->toBe([$user->id])
        ->and(UserIdentity::query()->pluck('provider_user_id')->all())->toBe(['sub-old']);
    $this->assertGuest('web');
});

it('refuses an unverified Google email that belongs to an existing account', function () {
    $user = User::factory()->create(['email' => 'sam@example.com']);
    googleAuthFake('sub-3', 'sam@example.com', verified: false);

    googleAuthCallback()->assertRedirect('/login?error=google_unverified');

    expect(UserIdentity::query()->count())->toBe(0)
        ->and(User::query()->pluck('id')->all())->toBe([$user->id]);
    $this->assertGuest('web');
    $this->getJson('/api/auth/me')->assertUnauthorized();
});

it('creates nothing for an unverified new Google email', function (mixed $verified) {
    googleAuthFake('sub-4', 'new@example.com', verified: $verified);

    googleAuthCallback()->assertRedirect('/login?error=google_unverified');

    expect(User::query()->count())->toBe(0)
        ->and(UserIdentity::query()->count())->toBe(0);
    $this->assertGuest('web');
})->with(['false' => false, 'string false' => 'false', 'missing' => null]);

it('counts the string "true" as verified', function () {
    googleAuthFake('sub-5', 'new@example.com', verified: 'true');

    googleAuthCallback()->assertRedirect('/');

    expect(User::query()->sole()->email)->toBe('new@example.com');
});

// A guest (users.guest) counts as signed out; signing up turns its row into the account

/** A guest signed in on this browser, with one finished match (30 points) and one in progress, both unranked. */
function googleAuthGuest(): User
{
    $guest = User::factory()->guest()->create();
    foreach ([now(), null] as $finishedAt) {
        Play::query()->create([
            'user_id' => $guest->id, 'round_set_id' => RoundSet::query()->create(['kind' => RoundSetKind::Solo])->id,
            'started_at' => now()->subMinutes(5), 'finished_at' => $finishedAt, 'total_score' => 30, 'ranked' => false,
        ]);
    }
    test()->actingAs($guest, 'web');

    return $guest;
}

it('sends a guest to Google as a visitor: no prompt and no started-by mark', function () {
    googleAuthGuest();
    $this->withSession(['auth.google_started_by' => 999]);

    $location = (string) $this->get('/auth/google/redirect')
        ->assertRedirect()
        ->assertSessionMissing('auth.google_started_by')
        ->headers->get('Location');

    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    expect($location)->toStartWith('https://accounts.google.com/')
        ->and($query)->not->toHaveKey('prompt');
});

it('turns the guest row into the account when a guest signs up with Google', function () {
    $guest = googleAuthGuest();
    $plays = $guest->plays()->orderBy('id')->pluck('id')->all();
    $token = $guest->remember_token;
    $this->get('/auth/google/redirect')->assertRedirect();
    googleAuthFake('sub-guest-new', 'new@example.com', 'Gary Lineker');

    $response = googleAuthCallback()->assertRedirect('/');

    $this->assertAuthenticatedAs($guest, 'web');
    $account = User::query()->sole();
    expect($account->id)->toBe($guest->id)
        ->and($account->guest)->toBeFalse()
        ->and($account->name)->toBe('Gary Lineker')
        ->and($account->email)->toBe('new@example.com')
        ->and($account->password)->toBeNull()
        ->and($account->email_verified_at)->not->toBeNull()
        ->and($account->last_seen_at)->toBeNull()
        ->and($account->remember_token)->not->toBe($token)
        ->and(UserIdentity::query()->sole()->only(['user_id', 'provider_user_id']))
        ->toBe(['user_id' => $guest->id, 'provider_user_id' => 'sub-guest-new'])
        ->and($account->plays()->orderBy('id')->pluck('id')->all())->toBe($plays)
        ->and($account->plays()->get()->map->ranked->all())->toBe([false, false]);

    googleAuthMeWithOnly(Auth::guard('web')->getRecallerName(), googleAuthRecaller($response))
        ->assertOk()
        ->assertJsonPath('user.id', $guest->id)
        ->assertJsonPath('user.guest', false);
});

it('signs a guest in to the account of a known Google sub and leaves the guest row its plays', function () {
    $account = User::factory()->withoutPassword()->create(['email' => 'old@example.com']);
    googleAuthLink($account, 'sub-known');
    $guest = googleAuthGuest();
    googleAuthFake('sub-known', 'old@example.com');

    googleAuthCallback()->assertRedirect('/');

    $this->assertAuthenticatedAs($account, 'web');
    expect(User::query()->count())->toBe(2)
        ->and($guest->fresh()->guest)->toBeTrue()
        ->and($guest->plays()->count())->toBe(2)
        ->and($account->plays()->count())->toBe(0)
        ->and(UserIdentity::query()->sole()->user_id)->toBe($account->id);
});

it('leaves a guest a guest when Google is refused', function () {
    $account = User::factory()->create(['email' => 'sam@example.com']);
    $guest = googleAuthGuest();
    googleAuthFake('sub-guest-taken', 'sam@example.com');

    googleAuthCallback()->assertRedirect('/login?error=google_email_taken');

    $this->assertAuthenticatedAs($guest, 'web');
    expect(User::query()->count())->toBe(2)
        ->and($guest->fresh()->guest)->toBeTrue()
        ->and($guest->fresh()->email)->toBeNull()
        ->and($guest->plays()->count())->toBe(2)
        ->and($account->plays()->count())->toBe(0)
        ->and(UserIdentity::query()->count())->toBe(0);
});

it('refuses a round trip started signed in that comes back to a guest row', function () {
    $user = googleAuthMode('link');
    $this->get('/auth/google/redirect')->assertRedirect()->assertSessionHas('auth.google_started_by', $user?->id);
    // The sign-in ended while the session stayed, and the browser became a guest in it.
    app('auth')->forgetGuards();
    $guest = googleAuthGuest();
    googleAuthFake('sub-new', 'new@example.com');

    googleAuthCallback()->assertRedirect('/login?error=google_failed');

    expect($guest->fresh()->guest)->toBeTrue()
        ->and(User::query()->count())->toBe(2)
        ->and(UserIdentity::query()->count())->toBe(0);
});

// Callback: failures

it('goes back to /login when the player cancels on Google, and creates nothing', function () {
    googleAuthCallback('error=access_denied&state=x')->assertRedirect('/login?error=google_cancelled');

    expect(User::query()->count())->toBe(0)
        ->and(UserIdentity::query()->count())->toBe(0);
    $this->assertGuest('web');
});

/** Puts the player in the mode's state before the callback: a guest, a Google-only player confirming, or a link. */
function googleAuthMode(string $mode): ?User
{
    if ($mode === 'guest') {
        return null;
    }
    if ($mode === 'confirm') {
        $user = User::factory()->withoutPassword()->create();
        googleAuthLink($user, 'sub-only');
        test()->actingAs($user, 'web');

        return $user;
    }
    $user = User::factory()->create(['password' => 'secret123']);
    test()->actingAs($user, 'web');
    test()->postJson('/api/account/google-link', ['current_password' => 'secret123'])->assertNoContent();

    return $user;
}

it('answers access_denied from Google with the cancelled code of each mode, and reports nothing', function (string $mode, string $expected) {
    Exceptions::fake();
    googleAuthMode($mode);

    googleAuthCallback('error=access_denied&state=x')
        ->assertRedirect($expected)
        ->assertSessionMissing('auth.google_confirmed');

    Exceptions::assertNothingReported();
    expect(UserIdentity::query()->count())->toBe($mode === 'confirm' ? 1 : 0);
})->with([
    'guest' => ['guest', '/login?error=google_cancelled'],
    'confirm' => ['confirm', '/account?google=cancelled'],
    'link' => ['link', '/account?google=link_cancelled'],
]);

it('answers any other error from Google with the failed code of each mode, and reports it', function (string $mode, string $expected, string $error) {
    Exceptions::fake();
    $user = googleAuthMode($mode);

    googleAuthCallback('error='.$error.'&state=x')
        ->assertRedirect($expected)
        ->assertSessionMissing('auth.google_confirmed');

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Google answered the callback with error='.$error.'.');
    expect(UserIdentity::query()->count())->toBe($mode === 'confirm' ? 1 : 0)
        ->and(User::query()->count())->toBe($user === null ? 0 : 1);
    if ($user === null) {
        $this->assertGuest('web');
    } else {
        $this->assertAuthenticatedAs($user, 'web');
    }
})->with([
    'guest' => ['guest', '/login?error=google_failed'],
    'confirm' => ['confirm', '/account?google=failed'],
    'link' => ['link', '/account?google=link_failed'],
])->with(['server_error', 'temporarily_unavailable', 'invalid_request']);

it('keeps the link intent after an error from Google other than access_denied', function () {
    $this->freezeTime();
    $user = googleAuthMode('link');

    googleAuthCallback('error=server_error&state=x')
        ->assertRedirect('/account?google=link_failed')
        ->assertSessionHas('auth.google_link', ['user_id' => $user?->id, 'at' => now()->timestamp]);
});

// A round trip a signed-in player started (a confirmation or a link) never signs in or creates an account when it comes
// back to a guest: the sign-in ended while the session stayed (a guard logout, an account gone elsewhere).

it('refuses a round trip started signed in that comes back to a guest', function (string $mode, string $sub, string $email) {
    $user = googleAuthMode($mode);
    $this->get('/auth/google/redirect')->assertRedirect()->assertSessionHas('auth.google_started_by', $user?->id);
    Auth::guard('web')->logout();
    app('auth')->forgetGuards();
    googleAuthFake($sub, $email);

    googleAuthCallback()
        ->assertRedirect('/login?error=google_failed')
        ->assertSessionMissing('auth.google_started_by');

    $this->assertGuest('web');
    expect(User::query()->count())->toBe(1)
        ->and(UserIdentity::query()->count())->toBe($mode === 'confirm' ? 1 : 0);

    // Used up: the next guest round trip signs in as usual.
    $this->get('/auth/google/redirect')->assertRedirect()->assertSessionMissing('auth.google_started_by');
    googleAuthCallback()->assertRedirect('/');
})->with([
    'confirm, the linked Google account' => ['confirm', 'sub-only', 'only@example.com'],
    'link, a new Google account' => ['link', 'sub-new', 'new@example.com'],
]);

it('forgets the started-by mark in every signed-in callback', function (string $query, string $expected) {
    googleAuthMode('link');
    $this->get('/auth/google/redirect')->assertRedirect()->assertSessionHas('auth.google_started_by');
    googleAuthFake('sub-new', 'new@example.com');

    googleAuthCallback($query)->assertRedirect($expected)->assertSessionMissing('auth.google_started_by');
})->with([
    'linked' => ['state=s&code=c', '/account?google=linked'],
    'cancelled' => ['error=access_denied&state=x', '/account?google=link_cancelled'],
]);

it('marks nothing for a guest, and a guest redirect drops a mark left from before', function () {
    $this->withSession(['auth.google_started_by' => 999]);

    $this->get('/auth/google/redirect')->assertRedirect()->assertSessionMissing('auth.google_started_by');
    googleAuthFake('sub-guest', 'guest@example.com');

    googleAuthCallback()->assertRedirect('/');
    $this->assertAuthenticated('web');
    expect(User::query()->sole()->email)->toBe('guest@example.com');
});

it('marks nothing when a password player is sent back without Google', function () {
    $this->actingAs(User::factory()->create(['password' => 'secret123']), 'web');

    $this->get('/auth/google/redirect')
        ->assertRedirect('/account?google=not_needed')
        ->assertSessionMissing('auth.google_started_by');
});

it('refuses a callback with a missing or mismatched state', function (string $query) {
    $this->get('/auth/google/redirect')->assertRedirect();

    googleAuthCallback($query)->assertRedirect('/login?error=google_failed');

    expect(User::query()->count())->toBe(0);
    $this->getJson('/api/auth/me')->assertUnauthorized();
})->with(['missing' => 'code=c', 'mismatched' => 'state=wrong&code=c']);

it('refuses a callback with a state but no redirect before it', function () {
    googleAuthCallback('state=s&code=c')->assertRedirect('/login?error=google_failed');

    $this->assertGuest('web');
});

it('goes back to /login when Google cannot be reached', function () {
    $mock = new MockHandler([new ConnectException('down', new PsrRequest('POST', 'https://www.googleapis.com/oauth2/v4/token'))]);
    config(['services.google.guzzle' => ['handler' => HandlerStack::create($mock)]]);

    $this->withSession(['state' => 'abc'])
        ->get('/auth/google/callback?state=abc&code=c')
        ->assertRedirect('/login?error=google_failed');

    expect($mock->count())->toBe(0)
        ->and(User::query()->count())->toBe(0);
    $this->assertGuest('web');
});

it('refuses a Google profile without a sub or an email', function (string $sub, string $email) {
    googleAuthFake($sub, $email);

    googleAuthCallback()->assertRedirect('/login?error=google_failed');

    expect(User::query()->count())->toBe(0);
    $this->assertGuest('web');
})->with(['no sub' => ['', 'new@example.com'], 'no email' => ['sub-6', '']]);

it('goes back to /login instead of failing when the account rows clash twice', function () {
    $tries = 0;
    UserIdentity::creating(function () use (&$tries): void {
        $tries++;
        throw new UniqueConstraintViolationException('mysql', 'insert into `user_identities`', [], new RuntimeException('Duplicate entry'));
    });
    googleAuthFake('sub-race', 'new@example.com');

    googleAuthCallback()->assertRedirect('/login?error=google_failed');

    expect($tries)->toBe(2)
        ->and(User::query()->count())->toBe(0)
        ->and(UserIdentity::query()->count())->toBe(0);
    $this->assertGuest('web');
});

/** A Google answer Socialite cannot read: its mapping or decoding throws this. */
function googleAuthBrokenAnswer(Throwable $error): void
{
    Socialite::fake('google', function () use ($error): never {
        throw $error;
    });
}

it('goes back with the failed code and reports it when Google answers with something unreadable', function (string $mode, Throwable $error) {
    Exceptions::fake();
    $expected = '/login?error=google_failed';
    if ($mode === 'confirm') {
        // A Google-only player confirming with Google.
        $user = User::factory()->withoutPassword()->create();
        googleAuthLink($user, 'sub-broken');
        $this->actingAs($user, 'web');
        $expected = '/account?google=failed';
    } elseif ($mode === 'link') {
        $user = User::factory()->create(['password' => 'secret123']);
        $this->actingAs($user, 'web');
        $this->postJson('/api/account/google-link', ['current_password' => 'secret123'])->assertNoContent();
        $expected = '/account?google=link_failed';
    }
    googleAuthBrokenAnswer($error);

    googleAuthCallback()
        ->assertRedirect($expected)
        ->assertSessionMissing('auth.google_confirmed');

    Exceptions::assertReported($error::class);
    expect(User::query()->count())->toBe($mode === 'guest' ? 0 : 1);
    if ($mode === 'guest') {
        $this->assertGuest('web');
    }
})->with([
    'guest' => 'guest',
    'confirm' => 'confirm',
    'link' => 'link',
])->with([
    'a type error' => fn () => new TypeError('Cannot assign array to property of type string'),
    'a runtime error' => fn () => new RuntimeException('Malformed JWT'),
    'a JSON error' => fn () => new JsonException('Syntax error'),
]);

it('does not report a failed state check: it is expected', function () {
    Exceptions::fake();

    $this->get('/auth/google/redirect')->assertRedirect();
    googleAuthCallback('state=wrong&code=c')->assertRedirect('/login?error=google_failed');

    Exceptions::assertNothingReported();
});

// Limits

it('throttles each Google route to 10 requests a minute', function (string $uri) {
    foreach (range(1, 10) as $_) {
        $this->get($uri)->assertRedirect();
    }

    $this->get($uri)->assertTooManyRequests();
})->with(['redirect' => '/auth/google/redirect', 'callback' => '/auth/google/callback?error=access_denied']);

it('counts the two Google routes apart from each other and from password login', function () {
    foreach (range(1, 10) as $_) {
        $this->get('/auth/google/redirect')->assertRedirect();
    }

    $this->get('/auth/google/callback?error=access_denied')->assertRedirect('/login?error=google_cancelled');
    $this->postJson('/api/auth/login', ['email' => 'nobody@example.com', 'password' => 'secret123'])->assertUnprocessable();
});

// Name

it('cuts a long Google name to 30 characters', function () {
    googleAuthFake('sub-7', 'long@example.com', 'Abcdefghijklmnopqrstuvwxyz abcdefgh');

    googleAuthCallback()->assertRedirect('/');

    expect(User::query()->sole()->name)->toBe('Abcdefghijklmnopqrstuvwxyz abc');
});

it('falls back to the email local part, cut to 30, for an empty Google name', function (?string $name) {
    googleAuthFake('sub-8', 'averyveryverylonglocalpartindeed@example.com', $name);

    googleAuthCallback()->assertRedirect('/');

    expect(User::query()->sole()->name)->toBe('averyveryverylonglocalpartinde');
})->with(['empty' => '', 'blank' => '   ', 'missing' => null]);

it('falls back to the email local part for a Google name that is not a string', function (mixed $name) {
    $profile = (new SocialiteUser)
        ->setRaw(['sub' => 'sub-9', 'email' => 'numbers@example.com', 'name' => $name, 'email_verified' => true])
        ->map(['id' => 'sub-9', 'name' => $name, 'email' => 'numbers@example.com']);
    Socialite::fake('google', $profile);

    googleAuthCallback()->assertRedirect('/');

    expect(User::query()->sole()->name)->toBe('numbers');
})->with(['int' => 123, 'array' => [['Gary']], 'bool' => true]);

// next is not carried through Google (decision 10)

it('ignores next and always lands on /', function () {
    $this->get('/auth/google/redirect?next=/account')->assertRedirect();
    expect(session()->has('url.intended'))->toBeFalse();

    googleAuthFake('sub-9', 'new@example.com');
    googleAuthCallback()->assertRedirect('/');
});

// Password login and the API shape

it('refuses password login for a Google-only account', function (string $password) {
    User::factory()->withoutPassword()->create(['email' => 'g@example.com']);

    $this->postJson('/api/auth/login', ['email' => 'g@example.com', 'password' => $password])
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', __('auth.failed'));
    $this->assertGuest('web');
})->with(['a password' => 'secret123', 'one character' => 'x']);

it('answers /api/auth/me with id, name, email, has_password and guest only, nothing about Google', function () {
    $user = User::factory()->withoutPassword()->create(['name' => 'Gary', 'email' => 'g@example.com']);
    googleAuthLink($user, 'sub-10');
    $this->actingAs($user, 'web');

    $response = $this->getJson('/api/auth/me')->assertOk();

    expect(array_keys($response->json('user')))->toBe(['id', 'name', 'email', 'has_password', 'guest'])
        ->and($response->json('user.has_password'))->toBeFalse()
        ->and($response->json('user.guest'))->toBeFalse();
    foreach (['google', 'sub', 'provider', 'token', 'user_identities', 'identities'] as $word) {
        expect($response->getContent())->not->toContain($word);
    }
});

// Remember me (decision 9)

it('keeps a Google-only player signed in through the remember cookie alone', function () {
    googleAuthFake('sub-11', 'new@example.com');
    $recaller = googleAuthRecaller(googleAuthCallback()->assertRedirect('/'));
    $user = User::query()->sole();

    googleAuthMeWithOnly(Auth::guard('web')->getRecallerName(), $recaller)
        ->assertOk()
        ->assertJsonPath('user.id', $user->id);
});

it('ends the remember cookie of a Google-only player on logout', function () {
    googleAuthFake('sub-12', 'new@example.com');
    $recaller = googleAuthRecaller(googleAuthCallback());

    $this->postJson('/api/auth/logout')->assertNoContent();

    googleAuthMeWithOnly(Auth::guard('web')->getRecallerName(), $recaller)->assertUnauthorized();
});

it('ends the remember cookie of a Google-only player when another device logs out the others', function () {
    googleAuthFake('sub-13', 'new@example.com');
    $recaller = googleAuthRecaller(googleAuthCallback());

    $this->postJson('/api/account/logout-other-devices')->assertOk();

    googleAuthMeWithOnly(Auth::guard('web')->getRecallerName(), $recaller)->assertUnauthorized();
});

it('ends the remember cookie of a Google-only player who sets a first password after confirming', function () {
    googleAuthFake('sub-14', 'new@example.com');
    $recaller = googleAuthRecaller(googleAuthCallback());

    // Signed in, the callback is a confirmation of the same sub.
    googleAuthCallback()->assertRedirect('/account?google=confirmed');
    $this->putJson('/api/account/password', ['password' => 'secret123', 'password_confirmation' => 'secret123'])
        ->assertOk()
        ->assertJsonPath('user.has_password', true);

    googleAuthMeWithOnly(Auth::guard('web')->getRecallerName(), $recaller)->assertUnauthorized();
});

it('still restores a password player from the remember cookie', function () {
    $user = User::factory()->create(['email' => 'sam@example.com', 'password' => 'secret123']);

    $response = $this->postJson('/api/auth/login', ['email' => 'sam@example.com', 'password' => 'secret123', 'remember' => true])
        ->assertOk();

    googleAuthMeWithOnly(Auth::guard('web')->getRecallerName(), googleAuthRecaller($response))
        ->assertOk()
        ->assertJsonPath('user.id', $user->id);
    expect(Hash::check('secret123', (string) $user->fresh()->password))->toBeTrue();
});

// Keys unset (decision 11)

it('answers 404 on both Google routes when a key is unset', function (string $key, ?string $value) {
    config(["services.google.{$key}" => $value]);

    foreach (['/auth/google/redirect', '/auth/google/callback?state=s&code=c'] as $uri) {
        $this->get($uri)->assertNotFound()->assertDontSee('<div id="app">', false);
    }
})->with([
    'no client id' => ['client_id', null],
    'empty client id' => ['client_id', ''],
    'no client secret' => ['client_secret', null],
    'empty client secret' => ['client_secret', ''],
]);

it('tells the SPA that Google sign-in is on when both keys are set', function () {
    $this->withoutVite();

    $this->get('/login')->assertOk()->assertSee('<meta name="google-enabled" content="1">', false);
});

it('tells the SPA that Google sign-in is off when a key is unset', function (string $key) {
    $this->withoutVite();
    config(["services.google.{$key}" => '']);

    $this->get('/login')->assertOk()->assertSee('<meta name="google-enabled" content="0">', false);
})->with(['client_id', 'client_secret']);

it('puts neither the client secret nor the client id on the pages', function (string $path) {
    $this->withoutVite();

    $this->get($path)->assertOk()->assertDontSee('test-secret-value', false)->assertDontSee('test-client-id', false);
})->with(['/login', '/register', '/account']);

// The browser-test driver

it('uses the real Google driver outside the local environment', function () {
    expect(app()->isLocal())->toBeFalse()
        ->and(Socialite::driver('google'))->toBeInstanceOf(GoogleProvider::class)
        ->not->toBeInstanceOf(E2eGoogleProvider::class);
});

it('uses the browser-test driver in the local environment', function () {
    $this->app['env'] = 'local';
    (new AppServiceProvider($this->app))->boot();
    Socialite::forgetDrivers();

    expect(Socialite::driver('google'))->toBeInstanceOf(E2eGoogleProvider::class);
});

/** A request to the callback with the given query and the given state in its session. */
function googleAuthE2eProvider(array $query, string $sessionState, MockHandler $mock): E2eGoogleProvider
{
    $request = Request::create('/auth/google/callback', 'GET', $query);
    $session = app('session')->driver();
    $session->put('state', $sessionState);
    $request->setLaravelSession($session);

    return new E2eGoogleProvider($request, 'test-client-id', 'test-secret-value', 'https://local-footy-knowledge.com/auth/google/callback', ['handler' => HandlerStack::create($mock)]);
}

function googleAuthE2eCode(array $profile): string
{
    return 'e2e:'.mb_rtrim(strtr(base64_encode((string) json_encode($profile)), '+/', '-_'), '=');
}

it('reads an @e2e.test profile from the code without calling Google', function () {
    $mock = new MockHandler([]);
    $code = googleAuthE2eCode(['sub' => 'e2e-sub', 'email' => 'p1@e2e.test', 'email_verified' => true, 'name' => 'Pat Player']);

    $user = googleAuthE2eProvider(['state' => 'abc', 'code' => $code], 'abc', $mock)->user();

    expect($user->getId())->toBe('e2e-sub')
        ->and($user->getEmail())->toBe('p1@e2e.test')
        ->and($user->getName())->toBe('Pat Player')
        ->and($user->getRaw()['email_verified'])->toBeTrue();
});

it('still checks the state for an @e2e.test profile', function () {
    $code = googleAuthE2eCode(['sub' => 'e2e-sub', 'email' => 'p1@e2e.test', 'email_verified' => true, 'name' => 'Pat']);

    googleAuthE2eProvider(['state' => 'wrong', 'code' => $code], 'abc', new MockHandler([]))->user();
})->throws(InvalidStateException::class);

it('hands every other code to Google', function (string $code) {
    googleAuthE2eProvider(['state' => 'abc', 'code' => $code], 'abc', new MockHandler([]))->user();
})->throws(OutOfBoundsException::class, 'Mock queue is empty')->with([
    'a real code' => '4/0AbCdEf',
    'another domain' => fn () => googleAuthE2eCode(['sub' => 's', 'email' => 'p1@example.com', 'email_verified' => true]),
    'a look-alike domain' => fn () => googleAuthE2eCode(['sub' => 'e2e-s', 'email' => 'p1@e2e.test.example.com', 'email_verified' => true]),
    // A real Google sub: a forged code must never sign in to an account linked to a real Google account.
    'a sub without the e2e- prefix' => fn () => googleAuthE2eCode(['sub' => '109876543210987654321', 'email' => 'p1@e2e.test', 'email_verified' => true]),
    'a numeric sub' => fn () => googleAuthE2eCode(['sub' => 42, 'email' => 'p1@e2e.test', 'email_verified' => true]),
    'no sub' => fn () => googleAuthE2eCode(['email' => 'p1@e2e.test', 'email_verified' => true]),
    'not base64 JSON' => 'e2e:%%%',
]);
