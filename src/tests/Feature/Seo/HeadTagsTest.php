<?php

use App\Game\GameTexts;
use App\Seo\SeoPage;

// Search engines and link previews read the raw HTML head and run no JavaScript: the public pages carry their title,
// description, canonical, Open Graph and Twitter card tags in the response (issue #65).

beforeEach(function () {
    // The page is the SPA shell; the built assets don't matter here.
    $this->withoutVite();
    config(['app.url' => 'https://footy-knowledge.com']);
    $this->app['env'] = 'production';
});

const SEO_HOME_DESCRIPTION = 'Footy Knowledge is a football quiz in five games: Longest Word, Connections, Quickfire, Step by Step and Associations.';

/**
 * The public pages with their exact title and description.
 *
 * @return array<string, array{string, string, string}>
 */
function seoPublicPages(): array
{
    return [
        '/' => ['/', 'Footy Knowledge – Football quiz', SEO_HOME_DESCRIPTION],
        '/games/longest_word' => [
            '/games/longest_word',
            'Longest Word – Footy Knowledge',
            'Stop the 12 letters, then make the longest footballer, club or football word you can in 60 seconds. 2 points a letter.',
        ],
        '/games/connections' => [
            '/games/connections',
            'Connections – Footy Knowledge',
            'Link each item on the left to its match on the right. One try per item, 2 points a link. You have 60 seconds.',
        ],
        '/games/quickfire' => [
            '/games/quickfire',
            'Quickfire – Footy Knowledge',
            'Ten questions. Right is +10, wrong is −5, skipping is 0. You have 60 seconds.',
        ],
        '/games/steps' => [
            '/games/steps',
            'Step by Step – Footy Knowledge',
            'Seven clues, hardest first. One guess per step: 20 points on step 1 down to 8 on step 7. You have 60 seconds.',
        ],
        '/games/associations' => [
            '/games/associations',
            'Associations – Footy Knowledge',
            'Open fields and guess columns or the final whenever you like. Columns 5 / 4 / 3 / 2 by fields opened; the final is 10 plus 5 for each unsolved column. You have 60 seconds.',
        ],
        '/privacy' => [
            '/privacy',
            'Privacy policy – Footy Knowledge',
            'What Footy Knowledge stores about players, who sees it and how Google sign-in is used.',
        ],
        '/terms' => [
            '/terms',
            'Terms of service – Footy Knowledge',
            'The terms of service of Footy Knowledge: acceptable use, no warranty and account termination.',
        ],
    ];
}

/** The part of the HTML before </head>. */
function seoHead(string $html): string
{
    $end = mb_strpos($html, '</head>');
    expect($end)->not->toBeFalse();

    return mb_substr($html, 0, (int) $end);
}

it('has the exact description of the home page', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee('<meta name="description" content="'.SEO_HOME_DESCRIPTION.'">', false);
});

it('has the exact title and description of each public page in the head', function (string $path, string $title, string $description) {
    $head = seoHead($this->get($path)->assertOk()->getContent());

    expect(mb_substr_count($head, '<title>'))->toBe(1)
        ->and($head)->toContain('<title>'.e($title).'</title>')
        ->and($head)->toContain('<meta name="description" content="'.e($description).'">');
})->with(seoPublicPages());

it('has the canonical, Open Graph and Twitter tags on each public page', function (string $path, string $title, string $description) {
    $head = seoHead($this->get($path)->assertOk()->getContent());
    $url = 'https://footy-knowledge.com'.$path;
    $image = 'https://footy-knowledge.com/images/og-card.png';

    expect(mb_substr_count($head, 'rel="canonical"'))->toBe(1);

    foreach ([
        '<link rel="canonical" href="'.$url.'">',
        '<meta property="og:type" content="website">',
        '<meta property="og:site_name" content="Footy Knowledge">',
        '<meta property="og:title" content="'.e($title).'">',
        '<meta property="og:description" content="'.e($description).'">',
        '<meta property="og:url" content="'.$url.'">',
        '<meta property="og:image" content="'.$image.'">',
        '<meta property="og:image:width" content="1200">',
        '<meta property="og:image:height" content="630">',
        '<meta name="twitter:card" content="summary_large_image">',
        '<meta name="twitter:title" content="'.e($title).'">',
        '<meta name="twitter:description" content="'.e($description).'">',
        '<meta name="twitter:image" content="'.$image.'">',
    ] as $tag) {
        expect($head)->toContain($tag);
    }
})->with(seoPublicPages());

it('gives the home page the canonical with a trailing slash', function () {
    $this->get('/')->assertSee('<link rel="canonical" href="https://footy-knowledge.com/">', false);
});

it('uses the host of APP_URL with https for every absolute URL', function () {
    config(['app.url' => 'http://example.test:8080']);

    $this->get('/terms')
        ->assertSee('<link rel="canonical" href="https://example.test/terms">', false)
        ->assertSee('<meta property="og:image" content="https://example.test/images/og-card.png">', false);
});

it('has one WebSite JSON-LD script in the head of the home page', function () {
    $head = seoHead($this->get('/')->assertOk()->getContent());

    expect(preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $head, $matches))->toBe(1);

    $data = json_decode($matches[1][0], true, flags: JSON_THROW_ON_ERROR);
    expect($data)->toBe([
        '@context' => 'https://schema.org',
        '@type' => 'WebSite',
        'name' => 'Footy Knowledge',
        'url' => 'https://footy-knowledge.com/',
    ])->and($data)->not->toHaveKey('potentialAction');
});

it('has no JSON-LD on the other pages', function (string $path) {
    $this->get($path)->assertDontSee('application/ld+json', false);
})->with(['/games/quickfire', '/privacy', '/terms', '/login', '/no-such-page']);

it('gives the private pages and the 404 the site title and the home description, without canonical or Open Graph', function (string $path) {
    $head = seoHead($this->get($path)->getContent());

    expect($head)->toContain('<title>Footy Knowledge</title>')
        ->and($head)->toContain('<meta name="description" content="'.SEO_HOME_DESCRIPTION.'">')
        ->and($head)->not->toContain('rel="canonical"')
        ->and($head)->not->toContain('og:')
        ->and($head)->not->toContain('twitter:');
})->with(['/login', '/account', '/games/quickfire/play', '/versus/123', '/no-such-page']);

// A visitor's public page also gets its view name and the static game texts (#64, SpaController::publicView());
// nothing in the view data comes from a model.
it('passes the shell nothing but the SEO page and, on a public page, the static game texts', function (string $path, ?string $view, ?string $key) {
    $data = $this->get($path)->original->getData();

    $public = $view === null ? [] : ['public' => $view, 'games' => GameTexts::all()];
    if ($key !== null) {
        $public += ['key' => $key, 'game' => GameTexts::all()[$key]];
    }

    expect(array_keys($data))->toBe(['seo', ...array_keys($public)])
        ->and($data['seo'])->toBeInstanceOf(SeoPage::class)
        ->and(array_diff_key($data, ['seo' => true]))->toBe($public);
})->with([
    '/' => ['/', 'public.home', null],
    '/games/connections' => ['/games/connections', 'public.game', 'connections'],
    '/play' => ['/play', null, null],
    '/no-such-page' => ['/no-such-page', null, null],
]);
