<?php

// Outside production (APP_ENV not production) every response Laravel sends carries X-Robots-Tag: noindex
// (App\Http\Middleware\NoIndexOutsideProduction), the 404s, the API and maintenance mode included.

beforeEach(function () {
    // The page is the SPA shell; the built assets don't matter here.
    $this->withoutVite();
    config(['app.url' => 'https://footy-knowledge.tail19737d.ts.net']);
});

it('runs the tests outside production', function () {
    expect(app()->environment('production'))->toBeFalse();
});

it('sends noindex on every response outside production', function (string $env) {
    $this->app['env'] = $env;

    $this->get('/')->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
    $this->get('/privacy')->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
    $this->get('/games/connections')->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
    $this->get('/login')->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
    $this->get('/no-such-page')->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex');
    $this->get('/robots.txt')->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
    $this->get('/sitemap.xml')->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex');
    $this->get('/up')->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
    $this->getJson('/api/auth/me')->assertUnauthorized()->assertHeader('X-Robots-Tag', 'noindex');
    $this->getJson('/api/no-such-endpoint')->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex');
})->with(['testing', 'local', 'staging']);

it('sends noindex on the maintenance page outside production', function () {
    // The array driver keeps maintenance inside this process (MaintenanceTest).
    expect(config('app.maintenance.driver'))->toBe('array');
    $this->artisan('down')->assertSuccessful();

    try {
        $this->get('/')->assertStatus(503)->assertHeader('X-Robots-Tag', 'noindex');
        $this->getJson('/api/auth/me')->assertStatus(503)->assertHeader('X-Robots-Tag', 'noindex');
    } finally {
        $this->artisan('up');
    }
});

it('still renders the head tags of a public page outside production', function () {
    $this->get('/terms')
        ->assertSee('<link rel="canonical" href="https://footy-knowledge.tail19737d.ts.net/terms">', false)
        ->assertDontSee('<meta name="robots"', false);
});

it('sends no noindex header on the public pages and crawler files in production', function () {
    $this->app['env'] = 'production';

    foreach (['/', '/privacy', '/robots.txt', '/sitemap.xml', '/up'] as $path) {
        $response = $this->get($path)->assertOk();
        expect($response->headers->has('X-Robots-Tag'))->toBeFalse("{$path} has X-Robots-Tag");
    }
});
