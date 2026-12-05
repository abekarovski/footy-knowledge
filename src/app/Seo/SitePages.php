<?php

namespace App\Seo;

/**
 * The paths of the Vue router (resources/js/router.ts) the server knows, and the head of each. SpaController answers
 * a known path with 200 and an unknown one with 404; the public pages are indexable and make up the sitemap, the
 * others carry noindex. tests/Feature/Seo/DriftTest.php fails when a router path is missing here, a path here is
 * missing from the router, or a game's title or description differs from GAMES in resources/js/stores/game.ts.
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

    /** The games by API key, in play order: title and description exactly as GAMES in stores/game.ts. */
    private const array GAMES = [
        'longest_word' => [
            'title' => 'Longest Word',
            'description' => 'Stop the 12 letters, then make the longest footballer, club or football word you can in 60 seconds. 2 points a letter.',
        ],
        'connections' => [
            'title' => 'Connections',
            'description' => 'Link each item on the left to its match on the right. One try per item, 2 points a link.',
        ],
        'quickfire' => [
            'title' => 'Quickfire',
            'description' => 'Ten questions. Right is +10, wrong is −5, skipping is 0.',
        ],
        'steps' => [
            'title' => 'Step by Step',
            'description' => 'Seven clues, hardest first. One guess per step: 20 points on step 1 down to 8 on step 7.',
        ],
        'associations' => [
            'title' => 'Associations',
            'description' => 'Open fields and guess columns or the final whenever you like. Columns 5 / 4 / 3 / 2 by fields opened; the final is 10 plus 5 for each unsolved column.',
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

        if (preg_match('#^/games/([a-z_]+)(/play|/leaderboard)?$#i', $original, $m) === 1 && isset(self::GAMES[$m[1]])) {
            $game = self::GAMES[$m[1]];

            return isset($m[2]) ? $this->privatePage($path) : $this->page($path, $game['title'].' – '.self::SITE_NAME, $game['description']);
        }

        if (in_array($path, self::PRIVATE, true) || preg_match('#^/versus/[0-9]+$#', $path) === 1) {
            return $this->privatePage($path);
        }

        // The router has /dev/kit only where the page carries the dev-kit meta: the local environment (app.blade.php).
        if ($path === '/dev/kit' && app()->isLocal()) {
            return $this->privatePage($path);
        }

        return null;
    }

    /**
     * Every path find() knows, concrete: /versus/123 stands for /versus/<digits>, /dev/kit only in the local
     * environment. tests/Feature/Seo/DriftTest.php checks each is a path of the Vue router.
     *
     * @return list<string>
     */
    public function knownPaths(): array
    {
        $paths = ['/', ...array_keys(self::LEGAL), ...self::PRIVATE, '/versus/123'];
        foreach (array_keys(self::GAMES) as $key) {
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
        return ['/', ...array_map(fn (string $key) => "/games/{$key}", array_keys(self::GAMES)), ...array_keys(self::LEGAL)];
    }

    /**
     * The games by API key with the title and description of their page.
     *
     * @return array<string, array{title: string, description: string}>
     */
    public function games(): array
    {
        return self::GAMES;
    }

    /** The absolute URL of a path: always https, on the host of APP_URL (/ gives https://<host>/). */
    public function url(string $path): string
    {
        $host = parse_url(config()->string('app.url'), PHP_URL_HOST);

        return 'https://'.(is_string($host) ? $host : '').$path;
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
