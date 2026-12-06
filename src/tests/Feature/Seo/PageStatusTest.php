<?php

use App\Models\User;

// The server knows the SPA's paths (App\Seo\SitePages): an unknown path answers 404 with the shell, so the SPA still
// renders; the private pages answer 200 with noindex as a meta tag and a header; the public pages carry neither.

beforeEach(function () {
    // The page is the SPA shell; the built assets don't matter here.
    $this->withoutVite();
    config(['app.url' => 'https://footy-knowledge.com']);
    $this->app['env'] = 'production';
});

const SEO_NOINDEX_META = '<meta name="robots" content="noindex">';

/** @return list<string> */
function seoGameKeys(): array
{
    return ['longest_word', 'connections', 'quickfire', 'steps', 'associations'];
}

/** @return list<string> */
function seoPrivatePaths(): array
{
    $paths = [
        '/login', '/register', '/account', '/play', '/games', '/leaderboard', '/history', '/stats', '/friends',
        '/versus', '/versus/play', '/versus/history', '/versus/123', '/friends/123',
    ];

    foreach (seoGameKeys() as $key) {
        $paths[] = "/games/{$key}/play";
        $paths[] = "/games/{$key}/leaderboard";
    }

    return $paths;
}

it('answers an unknown path with 404, the shell and noindex', function (string $path) {
    $this->get($path)
        ->assertNotFound()
        ->assertHeader('X-Robots-Tag', 'noindex')
        ->assertSee('<div id="app">', false)
        ->assertSee(SEO_NOINDEX_META, false);
})->with([
    '/no-such-page',
    '/games/no-such-key',
    '/games/no-such-key/play',
    '/games/no-such-key/leaderboard',
    '/games/quickfire/nope',
    '/versus/abc',
    '/versus/12a',
    '/friends/abc',
    '/friends/12a',
    '/privacy/extra',
    // The router matches paths in any letter case, but a game key only as written: /games/Quickfire goes to Games.
    '/games/Quickfire',
    '/games/QUICKFIRE/play',
]);

it('answers a public page with 200 and no noindex', function (string $path) {
    $response = $this->get($path)
        ->assertOk()
        ->assertSee('<div id="app">', false)
        ->assertDontSee('name="robots"', false);

    expect($response->headers->has('X-Robots-Tag'))->toBeFalse();
})->with(['/', '/games/longest_word', '/games/connections', '/games/quickfire', '/games/steps', '/games/associations', '/privacy', '/terms']);

it('answers a private page with 200, the noindex meta and the noindex header', function (string $path) {
    $this->get($path)
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex')
        ->assertSee('<div id="app">', false)
        ->assertSee(SEO_NOINDEX_META, false);
})->with(seoPrivatePaths());

it('answers the same for a signed-in player', function () {
    $this->actingAs(User::factory()->create());

    $this->get('/games/connections')->assertOk()->assertDontSee('name="robots"', false);
    $this->get('/account')->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
    $this->get('/no-such-page')->assertNotFound()->assertSee('<div id="app">', false);
});

it('ignores a trailing slash and the query string', function () {
    $this->get('/games/connections/')->assertOk();
    $this->get('/privacy?from=footer')->assertOk()
        ->assertSee('<link rel="canonical" href="https://footy-knowledge.com/privacy">', false);
});

it('matches a path in any letter case like the Vue router, with the lowercase path as canonical', function () {
    $this->get('/Privacy')->assertOk()
        ->assertSee('<link rel="canonical" href="https://footy-knowledge.com/privacy">', false);
    $this->get('/PLAY')->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
    $this->get('/GAMES/quickfire')->assertOk()
        ->assertSee('<link rel="canonical" href="https://footy-knowledge.com/games/quickfire">', false);
    $this->get('/Games/Quickfire/Play')->assertNotFound();
});

it('knows /dev/kit only in the local environment', function () {
    $this->get('/dev/kit')->assertNotFound()->assertSee(SEO_NOINDEX_META, false);

    $this->app['env'] = 'local';
    $this->get('/dev/kit')
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex')
        ->assertSee(SEO_NOINDEX_META, false);
});

it('keeps the API, the health check and the Google routes out of the shell', function () {
    $this->getJson('/api/no-such-endpoint')->assertNotFound()->assertDontSee('<div id="app">', false);
    $this->get('/up')->assertOk()->assertDontSee('<div id="app">', false);
    $this->get('/auth/google/redirect')->assertDontSee('<div id="app">', false);
});
