<?php

// /dev/kit is local only: the page carries the dev-kit meta flag only in the local environment, and the router
// registers the route only when the flag is there.

beforeEach(function () {
    // The page is the SPA shell; the built assets don't matter here.
    $this->withoutVite();
});

it('has no dev-kit meta outside the local environment', function () {
    expect(app()->isLocal())->toBeFalse();

    $this->get('/')->assertOk()->assertDontSee('name="dev-kit"', false);
});

it('has the dev-kit meta in the local environment', function () {
    $this->app['env'] = 'local';
    expect(app()->isLocal())->toBeTrue();

    $this->get('/')->assertOk()->assertSee('<meta name="dev-kit" content="1">', false);
});

// The page shell for phones: dark browser bar, edge to edge under the notch, installable through the web manifest.
it('has theme-color, viewport-fit=cover and the web manifest link', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee('<meta name="theme-color" content="#0a0e1a">', false)
        ->assertSee('viewport-fit=cover', false)
        ->assertSee('<link rel="manifest" href="/manifest.webmanifest">', false);
});
