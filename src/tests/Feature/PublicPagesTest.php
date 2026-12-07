<?php

use App\Game\GameTexts;
use App\Game\Rounds\Round as RoundHandler;
use App\Game\Rounds\Rounds;
use App\Models\Puzzle;
use App\Models\Round;
use App\Models\User;
use App\Seo\SitePages;

// A visitor (no session) gets server-rendered text at / and at /games/<key>, readable without JavaScript (issue #64).
// A guest and an account get the empty SPA shell, as every other path does.

beforeEach(function () {
    // The built assets don't matter here.
    $this->withoutVite();
});

/**
 * The five games as the original shows them: key => [key, title, text]. Copied from docs/reference/artifact.html:180-184,
 * not read through GameTexts, so that these tests fail when games.json drifts from the original.
 *
 * @return array<string, array{string, string, string}>
 */
function publicPageGames(): array
{
    return [
        'longest_word' => [
            'longest_word',
            'Longest Word',
            'Stop the 12 letters, then make the longest footballer, club or football word you can in 60 seconds. 2 points a letter.',
        ],
        'connections' => [
            'connections',
            'Connections',
            'Link each item on the left to its match on the right. One try per item, 2 points a link. You have 60 seconds.',
        ],
        'quickfire' => [
            'quickfire',
            'Quickfire',
            'Ten questions. Right is +10, wrong is −5, skipping is 0. You have 60 seconds.',
        ],
        'steps' => [
            'steps',
            'Step by Step',
            'Seven clues, hardest first. One guess per step: 20 points on step 1 down to 8 on step 7. You have 60 seconds.',
        ],
        'associations' => [
            'associations',
            'Associations',
            'Open fields and guess columns or the final whenever you like. Columns 5 / 4 / 3 / 2 by fields opened; the final is 10 plus 5 for each unsolved column. You have 60 seconds.',
        ],
    ];
}

/** The response from the app element on. The head's diagnostic reporter names [data-public] on every page. */
function publicPageBody(string $html): string
{
    expect($html)->toContain('<div id="app">');

    return mb_substr($html, (int) mb_strpos($html, '<div id="app">'));
}

/**
 * The text of every h1 of a page.
 *
 * @return list<string>
 */
function publicPageHeadings(string $html): array
{
    preg_match_all('#<h1\b[^>]*>(.*?)</h1>#s', $html, $matches);

    return array_map(fn (string $inner) => mb_trim(strip_tags($inner)), $matches[1]);
}

it('renders the landing page for a visitor', function () {
    $html = (string) $this->get('/')->assertOk()->getContent();

    expect(mb_substr_count($html, '<h1'))->toBe(1)
        ->and(publicPageHeadings($html))->toBe(['Footy Knowledge']);

    $body = publicPageBody($html);
    expect($body)->toContain('data-public')
        ->toContain(e(SitePages::HOME_DESCRIPTION))
        ->toContain('href="/play"')
        ->toContain('href="/login"')
        ->toContain('href="/register"')
        ->toContain('href="/privacy"')
        ->toContain('href="/terms"');

    foreach (publicPageGames() as [$key, $title, $text]) {
        expect($body)->toContain($title)
            ->toContain($text)
            ->toContain("href=\"/games/{$key}\"");
    }
});

it('renders the page of each game for a visitor', function (string $key, string $title, string $text) {
    $html = (string) $this->get("/games/{$key}")->assertOk()->getContent();

    expect(mb_substr_count($html, '<h1'))->toBe(1)
        ->and(publicPageHeadings($html))->toBe([$title]);

    expect(publicPageBody($html))->toContain('data-public')
        ->toContain($text)
        ->toContain("href=\"/games/{$key}/play\"")
        ->toContain('href="/"')
        ->toContain('href="/login"')
        ->toContain('href="/register"');
})->with(publicPageGames());

it('gives each public page its own title and description', function () {
    $titles = [];
    $descriptions = [];

    foreach (['/', ...array_map(fn (string $key) => "/games/{$key}", array_keys(publicPageGames()))] as $path) {
        $html = (string) $this->get($path)->assertOk()->getContent();

        expect(preg_match('#<title>([^<]+)</title>#', $html, $title))->toBe(1, "{$path} has no title");
        expect(preg_match('#<meta name="description" content="([^"]+)">#', $html, $description))->toBe(1, "{$path} has no description");

        $titles[$path] = $title[1];
        $descriptions[$path] = $description[1];
    }

    foreach (publicPageGames() as [$key, $gameTitle]) {
        expect($titles["/games/{$key}"])->toContain($gameTitle);
    }

    expect(array_unique($titles))->toHaveCount(6)
        ->and(array_unique($descriptions))->toHaveCount(6);
});

it('renders a game page with a trailing slash', function () {
    $html = (string) $this->get('/games/quickfire/')->assertOk()->getContent();

    expect(publicPageBody($html))->toContain('data-public')
        ->and(publicPageHeadings($html))->toBe(['Quickfire']);
});

it('answers an unknown game with a 404 and the shell', function (string $path) {
    $html = (string) $this->get($path)->assertNotFound()->getContent();

    expect(publicPageBody($html))->not->toContain('data-public')
        ->not->toContain('<h1');
})->with(['/games/unknown', '/games/end', '/games/Quickfire']);

it('serves the shell to a visitor on every other path', function (string $path) {
    $html = (string) $this->get($path)->assertOk()->getContent();

    expect(publicPageBody($html))->not->toContain('data-public');
})->with([
    '/privacy', '/terms', '/login', '/register', '/games', '/play', '/games/quickfire/play',
    '/games/quickfire/leaderboard', '/leaderboard', '/history', '/versus/12',
]);

it('serves the shell to a signed-in player', function (string $path) {
    $html = (string) $this->actingAs(User::factory()->create())->get($path)->assertOk()->getContent();

    expect(publicPageBody($html))->not->toContain('data-public')
        ->not->toContain('<h1');
})->with(['/', '/games/quickfire']);

it('serves the shell to a guest', function (string $path) {
    $html = (string) $this->actingAs(User::factory()->guest()->create())->get($path)->assertOk()->getContent();

    expect(publicPageBody($html))->not->toContain('data-public')
        ->not->toContain('<h1');
})->with(['/', '/games/quickfire']);

it('puts no puzzle solution and no round secret on a public page', function () {
    seedContent();
    startGame();
    startSingle('quickfire');
    auth()->forgetGuards();
    $this->assertGuest();

    $answers = [];
    $stored = [
        ...Puzzle::query()->get()->map(fn (Puzzle $puzzle) => $puzzle->solution)->all(),
        ...Round::query()->get()->map(fn (Round $round) => $round->secret ?? [])->all(),
    ];
    array_walk_recursive($stored, function (mixed $leaf) use (&$answers): void {
        if (is_string($leaf) && mb_strlen($leaf) >= 4 && ! is_numeric($leaf)) {
            $answers[$leaf] = true;
        }
    });
    $answers = array_map(strval(...), array_keys($answers));

    // Seeded values that are also words of the static page (a coincidence of the fixture), left out by name:
    $coincidences = [
        ' no ', // a negation among the accepted fragments of an Associations final; English in partials/diag.blade.php
        ' not ', // the same
    ];
    $answers = array_values(array_diff($answers, $coincidences));
    expect($answers)->not->toBeEmpty();

    foreach (['/', ...array_map(fn (string $key) => "/games/{$key}", array_keys(publicPageGames()))] as $path) {
        $html = (string) $this->get($path)->assertOk()->getContent();
        expect(publicPageBody($html))->toContain('data-public');

        $leaked = array_values(array_filter($answers, fn (string $answer) => str_contains($html, $answer)));
        expect($leaked)->toBe([], "{$path} carries seeded answers");
    }
});

it('reads the game texts for every round handler, in play order', function () {
    expect(array_keys(GameTexts::all()))->toBe(array_map(fn (RoundHandler $round) => $round->key(), Rounds::all()))
        ->and(GameTexts::find('quickfire')['title'] ?? null)->toBe('Quickfire')
        ->and(GameTexts::find('end'))->toBeNull()
        ->and(GameTexts::find('nope'))->toBeNull();

    foreach (publicPageGames() as [$key, $title, $text]) {
        expect(GameTexts::find($key))->toBe(['title' => $title, 'description' => $text]);
    }
});

it('names the game of a game page path', function (string $path, ?string $key) {
    expect(app(SitePages::class)->gameKey($path))->toBe($key);
})->with([
    ['/games/quickfire', 'quickfire'],
    ['/games/quickfire/', 'quickfire'],
    ['games/quickfire', 'quickfire'],
    ['/Games/quickfire', 'quickfire'],
    ['/games/quickfire/play', null],
    ['/games/quickfire/leaderboard', null],
    ['/games/Quickfire', null],
    ['/games', null],
    ['/', null],
    ['/games/end', null],
]);
