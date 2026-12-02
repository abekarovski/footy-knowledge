<?php

// /robots.txt and /sitemap.xml are Laravel routes (src/public/robots.txt is gone, so nginx passes the path on): in
// production robots.txt names the sitemap and the sitemap lists the public pages; elsewhere robots.txt disallows
// everything and there is no sitemap.

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['app.url' => 'https://footy-knowledge.com']);
});

it('has no static robots.txt that nginx would serve before Laravel', function () {
    expect(public_path('robots.txt'))->not->toBeFile();
});

it('keeps the open rules and names the sitemap in production', function () {
    $this->app['env'] = 'production';

    $response = $this->get('/robots.txt')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8');

    expect($response->getContent())->toBe("User-agent: *\nDisallow:\n\nSitemap: https://footy-knowledge.com/sitemap.xml\n")
        ->and($response->headers->has('X-Robots-Tag'))->toBeFalse();
});

it('lists exactly the public pages in the sitemap in production', function () {
    $this->app['env'] = 'production';

    $response = $this->get('/sitemap.xml')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/xml');

    $xml = simplexml_load_string((string) $response->getContent());
    expect($xml)->not->toBeFalse()
        ->and($xml->getName())->toBe('urlset')
        ->and($xml->getNamespaces())->toBe(['' => 'http://www.sitemaps.org/schemas/sitemap/0.9']);

    $locs = [];
    foreach ($xml->url as $url) {
        $locs[] = (string) $url->loc;
    }

    expect($locs)->toEqualCanonicalizing([
        'https://footy-knowledge.com/',
        'https://footy-knowledge.com/games/longest_word',
        'https://footy-knowledge.com/games/connections',
        'https://footy-knowledge.com/games/quickfire',
        'https://footy-knowledge.com/games/steps',
        'https://footy-knowledge.com/games/associations',
        'https://footy-knowledge.com/privacy',
        'https://footy-knowledge.com/terms',
    ])->and($locs)->toHaveCount(8);
});

it('disallows everything and names no sitemap outside production', function (string $env) {
    $this->app['env'] = $env;

    $response = $this->get('/robots.txt')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertHeader('X-Robots-Tag', 'noindex');

    expect($response->getContent())->toBe("User-agent: *\nDisallow: /\n");
})->with(['testing', 'local', 'staging']);

it('has no sitemap outside production', function (string $env) {
    $this->app['env'] = $env;

    $this->get('/sitemap.xml')
        ->assertNotFound()
        ->assertHeader('X-Robots-Tag', 'noindex')
        ->assertDontSee('<urlset', false);
})->with(['testing', 'local', 'staging']);

it('starts no session and sets no cookie on the crawler files', function (string $env, string $path) {
    $this->app['env'] = $env;
    // The persistent driver production uses: the array driver would hide a session row and the session cookie.
    config(['session.driver' => 'database']);

    $response = $this->get($path);

    expect($response->headers->has('Set-Cookie'))->toBeFalse()
        ->and($response->headers->getCookies())->toBe([])
        ->and(DB::table('sessions')->count())->toBe(0);
})->with([
    'robots in production' => ['production', '/robots.txt'],
    'sitemap in production' => ['production', '/sitemap.xml'],
    'robots in testing' => ['testing', '/robots.txt'],
    'sitemap in testing' => ['testing', '/sitemap.xml'],
]);
