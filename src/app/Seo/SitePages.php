<?php

namespace App\Seo;

use App\Game\GameTexts;

/**
 * The paths of the Vue router (resources/js/router.ts) the server knows, and the head of each. SpaController answers
 * a known path with 200 and an unknown one with 404; the public pages are indexable and make up the sitemap, the
 * others carry noindex. tests/Feature/Seo/DriftTest.php fails when a router path is missing here or a path here is
 * missing from the router. The game titles and descriptions come from resources/js/games.json (App\Game\GameTexts),
 * the file GAMES in resources/js/stores/game.ts reads too.
 */
final class SitePages
{
    public const string SITE_NAME = 'Footy Knowledge';

    public const string HOME_TITLE = 'Footy Knowledge – Football quiz';

    public const string HOME_DESCRIPTION = 'Footy Knowledge is a football quiz in five games: Longest Word, Connections, Quickfire, Step by Step and Associations.';

    /** The share card (1200 x 630, rendered by e2e/tools/og-card.ts). */
    public const string IMAGE_PATH = '/images/og-card.png';

    /** The public pages other than / and the game pages: title and description. */
    private const array LEGAL = [
        '/privacy' => [
            'title' => 'Privacy policy – Footy Knowledge',
            'description' => 'What Footy Knowledge stores about players, who sees it and how Google sign-in is used.',
        ],
        '/terms' => [
            'title' => 'Terms of service – Footy Knowledge',
            'description' => 'The terms of service of Footy Knowledge: acceptable use, no warranty and account termination.',
        ],
    ];

    /** The pages for players only, or personal or play pages: known (200) but noindex. */
    private const array PRIVATE = [
        '/login', '/register', '/account', '/play', '/games', '/leaderboard', '/history', '/stats', '/friends',
        '/versus', '/versus/play', '/versus/history',
    ];

    /**
     * The page at this path (leading and trailing slashes ignored), or null when the SPA has no such page. Like the Vue
     * router (not `sensitive`), the path matches in any letter case, but a game key only as written: the router
     * matches /games/Quickfire and the key guard sends it to Games. The page's URL is the lowercase path.
     */
    public function find(string $path): ?SeoPage
    {
        $original = '/'.mb_trim($path, '/');
        $path = mb_strtolower($original);

        if ($path === '/') {
            return $this->page($path, self::HOME_TITLE, self::HOME_DESCRIPTION, [
                '@context' => 'https://schema.org',
                '@type' => 'WebSite',
                'name' => self::SITE_NAME,
                'url' => $this->url('/'),
            ]);
        }

        if (isset(self::LEGAL[$path])) {
            return $this->page($path, self::LEGAL[$path]['title'], self::LEGAL[$path]['description']);
        }

        $gamePath = $this->gamePath($original);
        if ($gamePath !== null) {
            [$key, $sub] = $gamePath;
            $game = $this->games()[$key];

            return $sub ? $this->privatePage($path) : $this->page($path, $game['title'].' – '.self::SITE_NAME, $game['description']);
        }

        if (in_array($path, self::PRIVATE, true) || preg_match('#^/(versus|friends)/[0-9]+$#', $path) === 1) {
            return $this->privatePage($path);
        }

        // The router has /dev/kit only where the page carries the dev-kit meta: the local environment (app.blade.php).
        if ($path === '/dev/kit' && app()->isLocal()) {
            return $this->privatePage($path);
        }

        return null;
    }

    /**
     * The key of the game whose own page (/games/<key>) is at this path, matched as find() matches it; null for the
     * game's play and leaderboard pages and for every other path.
     */
    public function gameKey(string $path): ?string
    {
        $gamePath = $this->gamePath('/'.mb_trim($path, '/'));

        return $gamePath === null || $gamePath[1] ? null : $gamePath[0];
    }

    /**
     * Every path find() knows, concrete: /versus/123 and /friends/123 stand for /versus/<digits> and
     * /friends/<digits>, /dev/kit only in the local environment. tests/Feature/Seo/DriftTest.php checks each is a path
     * of the Vue router.
     *
     * @return list<string>
     */
    public function knownPaths(): array
    {
        $paths = ['/', ...array_keys(self::LEGAL), ...self::PRIVATE, '/versus/123', '/friends/123'];
        foreach (array_keys($this->games()) as $key) {
            array_push($paths, "/games/{$key}", "/games/{$key}/play", "/games/{$key}/leaderboard");
        }

        return app()->isLocal() ? [...$paths, '/dev/kit'] : $paths;
    }

    /** The head of the 404: the shell for an unknown path, noindex. */
    public function notFound(): SeoPage
    {
        return new SeoPage(self::SITE_NAME, self::HOME_DESCRIPTION, $this->url('/'), $this->url(self::IMAGE_PATH), false);
    }

    /**
     * The indexable paths, the sitemap's pages.
     *
     * @return list<string>
     */
    public function indexable(): array
    {
        return ['/', ...array_map(fn (string $key) => "/games/{$key}", array_keys($this->games())), ...array_keys(self::LEGAL)];
    }

    /**
     * The games by API key with the title and description of their page.
     *
     * @return array<string, array{title: string, description: string}>
     */
    public function games(): array
    {
        return GameTexts::all();
    }

    /** The absolute URL of a path: always https, on the host of APP_URL (/ gives https://<host>/). */
    public function url(string $path): string
    {
        $host = parse_url(config()->string('app.url'), PHP_URL_HOST);

        return 'https://'.(is_string($host) ? $host : '').$path;
    }

    /**
     * The game of a path under /games/<key>: its key and whether the path is a page below the game's own (play,
     * leaderboard); null for any other path and for an unknown key.
     *
     * @param  string  $path  with one leading and no trailing slash
     * @return array{string, bool}|null
     */
    private function gamePath(string $path): ?array
    {
        if (preg_match('#^/games/([a-z_]+)(/play|/leaderboard)?$#i', $path, $m) !== 1 || ! isset($this->games()[$m[1]])) {
            return null;
        }

        return [$m[1], isset($m[2])];
    }

    /** @param  array<string, string>|null  $jsonLd */
    private function page(string $path, string $title, string $description, ?array $jsonLd = null): SeoPage
    {
        return new SeoPage($title, $description, $this->url($path), $this->url(self::IMAGE_PATH), true, $jsonLd);
    }

    private function privatePage(string $path): SeoPage
    {
        return new SeoPage(self::SITE_NAME, self::HOME_DESCRIPTION, $this->url($path), $this->url(self::IMAGE_PATH), false);
    }
}
