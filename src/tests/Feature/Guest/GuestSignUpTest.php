<?php

use App\Accounts\GuestClaim;
use App\Enums\Game;
use App\Models\Play;
use App\Models\User;
use App\Models\WordSuggestion;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    // Sanctum treats requests from local-footy-knowledge.com as the SPA (session + CSRF).
    $this->withHeader('Referer', 'https://local-footy-knowledge.com');
    seedContent();
});

/** A guest signed in on this browser, with two finished matches (30 and 20 points) and one in progress (10). */
function guestSignUpPlayer(): User
{
    $guest = User::factory()->guest()->create();
    finishGameWithRightAnswers($guest, 3);
    finishGameWithRightAnswers($guest, 2);
    $game = startGame($guest);
    $puzzle = puzzleOf($game['id'], Game::Quickfire);
    play($game['id'], 'quickfire/answer', ['index' => 0, 'option' => $puzzle->solution['answer_index']])->assertOk();
    guestSignUpAs($guest);

    return $guest;
}

/** The next request comes from a browser signed in as this user on the web guard, with no user cached elsewhere. */
function guestSignUpAs(User $user): void
{
    app('auth')->forgetGuards();
    test()->actingAs($user, 'web');
}

/** @return array<string, string> */
function guestSignUpForm(string $email = 'new@example.com'): array
{
    return ['name' => 'Gary', 'email' => $email, 'password' => 'secret123', 'password_confirmation' => 'secret123'];
}

/** @return array<string, mixed> */
function guestSignUpRow(int $id): array
{
    return (array) DB::table('users')->where('id', $id)->first();
}

// Register

it('turns the guest row into the account on register, with every play and word suggestion', function () {
    $guest = guestSignUpPlayer();
    WordSuggestion::query()->create(['user_id' => $guest->id, 'word' => 'GOALIE']);
    $plays = Play::query()->orderBy('id')->pluck('id')->all();
    $current = $this->getJson('/api/games/current')->assertOk()->json();
    $token = $guest->remember_token;
    $users = User::query()->count();
    guestSignUpAs($guest);

    $this->postJson('/api/auth/register', guestSignUpForm())
        ->assertCreated()
        ->assertJsonPath('user.id', $guest->id)
        ->assertJsonPath('user.name', 'Gary')
        ->assertJsonPath('user.email', 'new@example.com')
        ->assertJsonPath('user.has_password', true)
        ->assertJsonPath('user.guest', false)
        ->assertCookieExpired(Auth::guard('web')->getRecallerName());

    $this->assertAuthenticated('web');
    $account = User::query()->findOrFail($guest->id);
    expect(User::query()->count())->toBe($users)
        ->and($account->guest)->toBeFalse()
        ->and($account->name)->toBe('Gary')
        ->and($account->email)->toBe('new@example.com')
        ->and(Hash::check('secret123', (string) $account->password))->toBeTrue()
        ->and($account->email_verified_at)->toBeNull()
        ->and($account->last_seen_at)->toBeNull()
        ->and($account->remember_token)->toHaveLength(60)->not->toBe($token)
        ->and($plays)->toHaveCount(3)
        ->and($account->plays()->orderBy('id')->pluck('id')->all())->toBe($plays)
        ->and($account->plays()->whereNotNull('finished_at')->get()->map->ranked->all())->toBe([false, false])
        ->and(WordSuggestion::query()->sole()->user_id)->toBe($account->id)
        ->and(DB::table('leaderboard_entries')->count())->toBe(0);

    // The next requests read the account from the session.
    app('auth')->forgetGuards();
    $this->getJson('/api/me/games')->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.score', 20)
        ->assertJsonPath('data.1.score', 30);
    $this->getJson('/api/me/stats')->assertOk()->assertJsonPath('played', 2)->assertJsonPath('best', 30);

    $after = $this->getJson('/api/games/current')->assertOk()->json();
    expect($after['id'])->toBe($current['id'])
        ->and($after['total'])->toBe(10)
        ->and(array_column($after['rounds'], 'score'))->toBe(array_column($current['rounds'], 'score'));
    $this->getJson('/api/leaderboard')->assertOk()->assertJsonCount(0, 'data');

    $new = $this->postJson('/api/games')->assertCreated()->json('id');
    expect(Play::query()->findOrFail($new)->ranked)->toBeTrue()
        ->and(Play::query()->findOrFail($current['id'])->ranked)->toBeFalse();
});

it('registers a visitor without a guest session as before: a new user and no play moved', function () {
    $guest = guestSignUpPlayer();
    // Another browser: nobody is signed in.
    app('auth')->forgetGuards();
    app('session')->driver()->flush();
    $row = guestSignUpRow($guest->id);
    $plays = DB::table('plays')->orderBy('id')->get()->all();
    $users = User::query()->count();

    $response = $this->postJson('/api/auth/register', guestSignUpForm())
        ->assertCreated()
        ->assertJsonPath('user.guest', false)
        ->assertCookieMissing(Auth::guard('web')->getRecallerName());

    expect($response->json('user.id'))->not->toBe($guest->id)
        ->and(User::query()->count())->toBe($users + 1)
        ->and(guestSignUpRow($guest->id))->toEqual($row)
        ->and(DB::table('plays')->orderBy('id')->get()->all())->toEqual($plays);
});

it('leaves the guest row as it is when the email is taken', function () {
    User::factory()->create(['email' => 'sam@example.com']);
    $guest = guestSignUpPlayer();
    $row = guestSignUpRow($guest->id);
    $users = User::query()->count();

    $this->postJson('/api/auth/register', guestSignUpForm('sam@example.com'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');

    expect(guestSignUpRow($guest->id))->toEqual($row)
        ->and(User::query()->count())->toBe($users)
        ->and(Play::query()->where('user_id', $guest->id)->count())->toBe(3);
    $this->assertAuthenticatedAs($guest, 'web');
});

// Login: nothing is moved

it('moves no play when a guest logs in to an account, and ends the guest remember cookie', function () {
    $account = User::factory()->create(['email' => 'sam@example.com', 'password' => 'secret123']);
    $guest = guestSignUpPlayer();
    $row = guestSignUpRow($guest->id);

    $this->postJson('/api/auth/login', ['email' => 'sam@example.com', 'password' => 'secret123'])
        ->assertOk()
        ->assertJsonPath('user.id', $account->id)
        ->assertCookieExpired(Auth::guard('web')->getRecallerName());

    $this->assertAuthenticatedAs($account, 'web');
    expect(guestSignUpRow($guest->id))->toEqual($row)
        ->and(User::query()->findOrFail($guest->id)->guest)->toBeTrue()
        ->and(Play::query()->where('user_id', $guest->id)->count())->toBe(3)
        ->and($account->plays()->count())->toBe(0);
    app('auth')->forgetGuards();
    $this->getJson('/api/me/games')->assertOk()->assertJsonCount(0, 'data');
});

it('gives a guest who logs in with "Keep me logged in" the remember cookie of the account', function () {
    $account = User::factory()->create(['email' => 'sam@example.com', 'password' => 'secret123']);
    $guest = guestSignUpPlayer();
    $recaller = Auth::guard('web')->getRecallerName();

    $response = $this->postJson('/api/auth/login', ['email' => 'sam@example.com', 'password' => 'secret123', 'remember' => true])
        ->assertOk()
        ->assertCookieNotExpired($recaller);

    expect((string) $response->getCookie($recaller)?->getValue())
        ->toStartWith($account->id.'|'.$account->fresh()->remember_token.'|')
        ->and(Play::query()->where('user_id', $guest->id)->count())->toBe(3)
        ->and($account->plays()->count())->toBe(0);
});

// The claim

it('claims nothing for a row that is no longer a guest', function () {
    $guest = User::factory()->guest()->create();
    // Another request claimed the row after this one read it.
    DB::table('users')->where('id', $guest->id)->update(['guest' => false, 'name' => 'First', 'email' => 'first@example.com']);
    $row = guestSignUpRow($guest->id);

    $claimed = GuestClaim::claim($guest, ['name' => 'Second', 'email' => 'second@example.com', 'password' => 'secret123']);

    expect($claimed)->toBeNull()
        ->and(guestSignUpRow($guest->id))->toEqual($row);
});
