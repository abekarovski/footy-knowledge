<?php

use App\Models\User;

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
    ['POST', '/api/games'],
    ['GET', '/api/games/current'],
    ['GET', '/api/leaderboard'],
    ['GET', '/api/me/games'],
    ['POST', '/api/games/9d0f1e7a-1111-4a2b-8c3d-000000000000/steps/next'],
]);

it('serves the SPA shell on any path but not on the API', function () {
    $this->get('/')->assertOk()->assertSee('<div id="app">', false);
    $this->get('/leaderboard')->assertOk()->assertSee('<div id="app">', false);
    $this->getJson('/api/nope')->assertNotFound();
});
