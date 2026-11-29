<?php

use Illuminate\Foundation\Http\MaintenanceModeBypassCookie;
use Illuminate\Support\Str;

// Maintenance mode (issue #20): pages answer 503 with the "coming soon" page (errors/503.blade.php), /api/* answers
// 503 JSON, /up stays 200, and the --secret bypass cookie lets the developer use the full app.

beforeEach(function () {
    // The array driver keeps maintenance inside this process: the file driver would write storage/framework/down,
    // which the bind mount shares with the running stack.
    expect(config('app.maintenance.driver'))->toBe('array');

    $this->secret = Str::random(32);
    $this->artisan('down', ['--secret' => $this->secret])->assertSuccessful();
});

afterEach(function () {
    // Also removes storage/framework/maintenance.php, which down writes whatever the driver.
    $this->artisan('up');
});

it('answers every page path with the 503 coming soon page', function (string $path) {
    $this->get($path)
        ->assertStatus(503)
        ->assertHeader('Content-Type', 'text/html; charset=utf-8')
        ->assertSee('in development')
        ->assertSee('coming soon')
        ->assertDontSee('/build/', false)
        ->assertDontSee('type="password"', false)
        ->assertDontSee('id="app"', false)
        ->assertSee('--c-night', false)
        ->assertDontSee($this->secret);
})->with(['/', '/login', '/any/unknown/spa/path', '/leaderboard']);

it('loads the two fonts from public/fonts', function () {
    $response = $this->get('/')->assertStatus(503);

    foreach (['barlow-latin-400-normal.woff2', 'barlow-condensed-latin-800-italic.woff2'] as $font) {
        $response->assertSee("/fonts/{$font}", false);
        expect(public_path("fonts/{$font}"))->toBeFile();
    }
});

it('answers the API with 503 JSON however it is called', function (string $method, string $uri, bool $json) {
    $response = $json ? $this->json($method, $uri) : $this->call($method, $uri);

    $response->assertStatus(503)
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonPath('message', 'Service Unavailable')
        ->assertDontSee($this->secret);
})->with([
    'GET /api/auth/me' => ['GET', '/api/auth/me', false],
    'GET /api/auth/me as JSON' => ['GET', '/api/auth/me', true],
    'GET /api/leaderboard' => ['GET', '/api/leaderboard', false],
    'GET /api/leaderboard as JSON' => ['GET', '/api/leaderboard', true],
    'POST /api/auth/login' => ['POST', '/api/auth/login', false],
    'POST /api/auth/login as JSON' => ['POST', '/api/auth/login', true],
]);

it('keeps /up answering 200', function () {
    $this->get('/up')->assertOk();

    expect(app()->maintenanceMode()->data()['except'])->toContain('/up');
});

it('sets the bypass cookie on the secret path', function () {
    $this->get('/'.$this->secret)
        ->assertRedirect('/')
        ->assertPlainCookie('laravel_maintenance');
});

it('serves the full app with the bypass cookie', function () {
    $cookie = $this->get('/'.$this->secret)->getCookie('laravel_maintenance', false);
    expect($cookie)->not->toBeNull();

    // JSON requests carry cookies only with credentials, as the SPA's fetch does.
    $this->withCredentials()->withUnencryptedCookie('laravel_maintenance', $cookie->getValue());

    $this->withoutVite()->get('/login')->assertOk()->assertSee('<div id="app">', false);
    $this->getJson('/api/auth/me')->assertUnauthorized();

    // Sanctum treats requests from local-footy-knowledge.com as the SPA (session + CSRF).
    $this->withHeader('Referer', 'https://local-footy-knowledge.com');
    $this->postJson('/api/auth/register', [
        'name' => 'Aleks', 'email' => 'a@example.com', 'password' => 'secret123', 'password_confirmation' => 'secret123',
    ])->assertCreated();
    $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.email', 'a@example.com');
});

it('refuses a bypass cookie that is not valid for the secret', function (string $value) {
    $this->withCredentials()->withUnencryptedCookie('laravel_maintenance', $value);

    $this->get('/')->assertStatus(503)->assertSee('coming soon');
    $this->getJson('/api/auth/me')->assertStatus(503);
})->with([
    'garbage' => ['not-a-cookie'],
    'other secret' => fn () => MaintenanceModeBypassCookie::create('other-secret')->getValue(),
]);

it('serves the app again after up', function () {
    $this->artisan('up')->assertSuccessful();

    $this->withoutVite()->get('/')->assertOk()->assertSee('<div id="app">', false);
    $this->getJson('/api/auth/me')->assertUnauthorized()->assertHeader('Content-Type', 'application/json');
    $this->get('/up')->assertOk();
});
