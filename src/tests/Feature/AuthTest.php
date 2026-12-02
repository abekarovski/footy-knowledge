<?php

use App\Models\User;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    // Sanctum treats requests from local-footy-knowledge.com as the SPA (session + CSRF).
    $this->withHeader('Referer', 'https://local-footy-knowledge.com');
});

it('registers and logs the player in', function () {
    $this->postJson('/api/auth/register', [
        'name' => 'Aleks', 'email' => 'a@example.com', 'password' => 'secret123', 'password_confirmation' => 'secret123',
    ])->assertCreated()->assertJsonPath('user.name', 'Aleks')->assertJsonMissingPath('user.password');

    $this->assertAuthenticated('web');
    $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.email', 'a@example.com');
});

it('refuses a taken email and a short or unconfirmed password', function () {
    User::factory()->create(['email' => 'a@example.com']);

    $this->postJson('/api/auth/register', [
        'name' => 'X', 'email' => 'a@example.com', 'password' => 'short', 'password_confirmation' => 'other',
    ])->assertUnprocessable()->assertJsonValidationErrors(['email', 'password']);
});

it('logs in with the right password only', function () {
    $user = User::factory()->create(['email' => 'a@example.com', 'password' => 'secret123']);

    $this->postJson('/api/auth/login', ['email' => 'a@example.com', 'password' => 'wrong'])
        ->assertUnprocessable()->assertJsonValidationErrors('email');
    $this->assertGuest('web');

    $this->postJson('/api/auth/login', ['email' => 'a@example.com', 'password' => 'secret123', 'remember' => true])
        ->assertOk()->assertJsonPath('user.id', $user->id);
    $this->assertAuthenticatedAs($user, 'web');
});

it('throttles login to 5 attempts a minute', function () {
    User::factory()->create(['email' => 'a@example.com']);

    foreach (range(1, 5) as $_) {
        $this->postJson('/api/auth/login', ['email' => 'a@example.com', 'password' => 'wrong'])->assertUnprocessable();
    }
    $this->postJson('/api/auth/login', ['email' => 'a@example.com', 'password' => 'wrong'])->assertTooManyRequests();
});

it('logs out', function () {
    $this->actingAs(User::factory()->create(), 'web');

    $this->postJson('/api/auth/logout')->assertNoContent();
    $this->assertGuest('web');
});

it('answers 401 to guests', function (string $method, string $uri) {
    $this->json($method, $uri)->assertUnauthorized();
})->with([
    ['GET', '/api/auth/me'],
    ['POST', '/api/auth/logout'],
]);

it('serves the SPA shell on any path but not on the API', function () {
    $this->get('/')->assertOk()->assertSee('<div id="app">', false);
    $this->get('/leaderboard')->assertOk()->assertSee('<div id="app">', false);
    $this->getJson('/api/nope')->assertNotFound();
});

// Name length

it('registers with a name of 30 characters', function () {
    $name = str_repeat('n', 30);

    $this->postJson('/api/auth/register', [
        'name' => $name, 'email' => 'long@example.com', 'password' => 'secret123', 'password_confirmation' => 'secret123',
    ])->assertCreated()->assertJsonPath('user.name', $name);

    expect(User::query()->where('email', 'long@example.com')->sole()->name)->toBe($name);
});

it('refuses to register with a name of 31 characters', function () {
    $this->postJson('/api/auth/register', [
        'name' => str_repeat('n', 31), 'email' => 'long@example.com', 'password' => 'secret123', 'password_confirmation' => 'secret123',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => 'The name field must not be greater than 30 characters.'])
        ->assertJsonMissingValidationErrors(['email', 'password']);

    expect(User::query()->count())->toBe(0);
    $this->assertGuest('web');
});

/** Sends $name to register (as a guest) or to the account's name change (as a signed-in player). */
function authSendName(string $endpoint, string $name): TestResponse
{
    if ($endpoint === 'rename') {
        test()->actingAs(User::factory()->create(['name' => 'Sam Keeper']));

        return test()->putJson('/api/account/name', ['name' => $name]);
    }

    return test()->postJson('/api/auth/register', [
        'name' => $name, 'email' => 'accent@example.com', 'password' => 'secret123', 'password_confirmation' => 'secret123',
    ]);
}

it('counts the name in characters, not bytes: 30 accented letters pass', function (string $endpoint) {
    $name = str_repeat('é', 30);
    expect(mb_strlen($name, '8bit'))->toBe(60);

    authSendName($endpoint, $name)->assertSuccessful()->assertJsonPath('user.name', $name);

    expect(User::query()->where('name', $name)->exists())->toBeTrue();
})->with(['register', 'rename']);

it('counts the name in characters, not bytes: 31 accented letters are refused', function (string $endpoint) {
    $name = str_repeat('é', 31);

    authSendName($endpoint, $name)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => 'The name field must not be greater than 30 characters.']);

    expect(User::query()->where('name', $name)->exists())->toBeFalse();
})->with(['register', 'rename']);
