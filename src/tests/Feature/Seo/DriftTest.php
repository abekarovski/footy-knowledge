<?php

use App\Game\GameTexts;
use App\Game\Rounds\Round;
use App\Game\Rounds\Rounds;
use App\Seo\SitePages;

// The server's list of known paths (SitePages, which decides 200 or 404) follows the Vue router: a path added on one
// side fails here until the other follows. The game titles and descriptions have one source, resources/js/games.json,
// read by App\Game\GameTexts and by GAMES in stores/game.ts, which keeps no text of its own.

/**
 * Every concrete path the Vue router serves, read from router.ts: children get a leading /, :key becomes each game key,
 * :id(\\d+) becomes 123, the catch-all is skipped.
 *
 * @return list<string>
 */
function seoRouterPaths(): array
{
    $source = (string) file_get_contents(resource_path('js/router.ts'));
    preg_match_all("/\\bpath:\\s*'([^']*)'/", $source, $matches);
    expect($matches[1])->not->toBeEmpty();

    $keys = array_map(fn (Round $round) => $round->key(), Rounds::all());
    $paths = [];
    foreach ($matches[1] as $path) {
        if ($path === '/:pathMatch(.*)*') {
            continue;
        }
        $path = '/'.mb_ltrim($path, '/');
        $path = (string) preg_replace('/:id\([^)]*\)/', '123', $path);

        $expanded = str_contains($path, ':key')
            ? array_map(fn (string $key) => str_replace(':key', $key, $path), $keys)
            : [$path];
        foreach ($expanded as $concrete) {
            expect($concrete)->not->toContain(':', "router.ts path {$concrete} has a parameter this test does not expand");
            $paths[] = $concrete;
        }
    }

    return $paths;
}

it('knows every path of the Vue router', function () {
    // /dev/kit is a router path only where the dev-kit meta exists: the local environment.
    $this->app['env'] = 'local';
    $pages = app(SitePages::class);

    $paths = seoRouterPaths();
    expect($paths)->toContain('/', '/play', '/games/quickfire/play', '/versus/123', '/friends/123', '/privacy', '/dev/kit');

    foreach ($paths as $path) {
        expect($pages->find($path))->not->toBeNull("router.ts path {$path} is missing from SitePages");
    }
});

it('has every path it knows in the Vue router', function () {
    $this->app['env'] = 'local';
    $pages = app(SitePages::class);

    $known = $pages->knownPaths();
    expect($known)->toContain('/', '/privacy', '/login', '/games/quickfire', '/games/quickfire/play', '/versus/123', '/friends/123', '/dev/kit');

    $routerPaths = seoRouterPaths();
    foreach ($known as $path) {
        expect($pages->find($path))->not->toBeNull("SitePages::knownPaths() lists {$path}, which find() does not know");
        expect($routerPaths)->toContain($path);
    }
});

it('lists /dev/kit among its paths only in the local environment', function () {
    expect(app(SitePages::class)->knownPaths())->not->toContain('/dev/kit');
});

it('reads the five games from games.json', function () {
    $games = GameTexts::all();
    expect(array_keys($games))->toBe(['longest_word', 'connections', 'quickfire', 'steps', 'associations']);

    foreach ($games as $game) {
        expect($game['title'])->toBeString()->not->toBeEmpty()
            ->and($game['description'])->toBeString()->not->toBeEmpty();
    }
});

it('builds GAMES in stores/game.ts from games.json, with no game text of its own', function () {
    $source = (string) file_get_contents(resource_path('js/stores/game.ts'));

    expect($source)->toContain("'../games.json'")
        ->and(preg_match_all('/description:\s*[\'"\x60]/', $source))->toBe(0);
});

it('has a game page for every round handler and no other', function () {
    $keys = array_map(fn (Round $round) => $round->key(), Rounds::all());

    expect(array_keys(app(SitePages::class)->games()))->toBe($keys);
});
