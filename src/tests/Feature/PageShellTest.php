<?php

use Illuminate\Support\Str;

// The SPA shell (resources/views/app.blade.php). TEMPORARY (issue #77, removed with the reporter in step 3): the
// white-screen reporter is the first script in the head, before every link and the Vite entry, so it still runs when the
// stylesheet or the entry module never loads.

beforeEach(function () {
    $this->withoutVite();
});

/**
 * The reporter's script element: the first script of the page, with its tags.
 */
function reporterScript(string $html): string
{
    expect(preg_match('~<script>.*?</script>~s', $html, $m))->toBe(1);

    return $m[0];
}

it('puts the reporter right after the charset meta and before the first link', function (string $path) {
    $html = $this->get($path)->getContent();

    expect(preg_match('~<meta charset="utf-8">\s*<script>~', $html))->toBe(1);

    $script = mb_strpos($html, '<script');
    $charset = mb_strpos($html, '<meta charset="utf-8">');
    $link = mb_strpos($html, '<link');
    expect($charset)->toBeInt()->and($script)->toBeGreaterThan($charset)->and($link)->toBeInt()->and($script)->toBeLessThan($link);
})->with(['/', '/login', '/versus/123', '/no-such-page']);

it('sends to /__diag and leaves no Blade syntax in the output', function (string $path) {
    $html = $this->get($path)->getContent();

    expect(reporterScript($html))->toContain('/__diag');
    expect($html)->not->toContain('{{')->not->toContain('@verbatim')->not->toContain('@endverbatim')->not->toContain('{{--');
})->with(['/', '/login', '/versus/123', '/no-such-page']);

it('keeps the csrf token and the head tags of private pages out of the reporter', function (string $path) {
    $html = $this->get($path)->getContent();

    expect(preg_match('~<meta name="csrf-token" content="([^"]+)">~', $html, $m))->toBe(1);
    $script = reporterScript($html);

    expect($script)->not->toContain($m[1]);
    // HeadTagsTest forbids these in the head of a page that is not indexable.
    foreach (['og:', 'twitter:', 'rel="canonical"', 'application/ld+json', 'csrf'] as $forbidden) {
        expect($script)->not->toContain($forbidden);
    }
})->with(['/', '/login', '/versus/123', '/no-such-page']);

it('does not read what must stay on the page', function () {
    $script = reporterScript($this->get('/login')->getContent());

    // No cookie value and no storage value but its own last report: only document.cookie's names and localStorage's
    // keys are read.
    expect(mb_substr_count($script, 'getItem('))->toBe(1)->and($script)->toContain('getItem(STORE)');
    expect($script)->not->toContain('sessionStorage')->not->toContain('location.search');
});

it('sends both transports without a referrer', function () {
    $script = reporterScript($this->get('/login')->getContent());

    expect($script)->toContain("img.referrerPolicy = 'no-referrer'")->toContain("referrerPolicy: 'no-referrer'");
});

it('sends the image transport only where img.referrerPolicy exists, and counts only a 204 as delivered', function () {
    $script = reporterScript($this->get('/login')->getContent());

    // Safari before 14 ignores img.referrerPolicy and would send the page URL as Referer.
    expect($script)->toContain("'referrerPolicy' in HTMLImageElement.prototype");
    // A 502 from a proxy during a deploy is an HTTP answer, not a delivery.
    expect($script)->toContain('r.status === 204');
    expect($script)->not->toContain('.then(function () { return true; }');
    // One declaration of each variable.
    expect(mb_substr_count($script, 'var lastStored'))->toBe(1);
});

it('probes with the page\'s own credentials mode, so a force-cache probe can match the page\'s cache entry', function () {
    $script = reporterScript($this->get('/login')->getContent());

    // The page's module script and modulepreloads carry no crossorigin attribute: same-origin credentials. Only the
    // probes' options are meant here; the report's own fetch sends none.
    expect(preg_match('~var opts = \{[^}]*\};~', $script, $m))->toBe(1);
    expect($m[0])->toContain("credentials: 'same-origin'")->not->toContain("'omit'");
    // The probes' requests carry no Referer either: the page's query string stays out of the log.
    expect($m[0])->toContain("referrerPolicy: 'no-referrer'");
});

it('reports a stylesheet of another origin only as a count', function () {
    $script = reporterScript($this->get('/login')->getContent());

    // Both lists of stylesheets go through the same-origin rule; a foreign sheet is counted, never named.
    expect($script)->toContain('sheetsForeign')->toContain('function sameOrigin(');
    expect(preg_match('~function sheets\(\) \{.*?\n        \}~s', $script, $m))->toBe(1);
    expect($m[0])->toContain('sameOrigin(')->toContain('foreign++');
    expect(preg_match('~function entryUrls\(\) \{.*?\n        \}~s', $script, $m))->toBe(1);
    expect($m[0])->toContain('ownOrigin(');
});

it('replaces a lone surrogate before encoding, in ES5 syntax', function () {
    $script = reporterScript($this->get('/login')->getContent());

    expect($script)->toContain('function wellFormed(')->toContain('\\uFFFD');
    expect(preg_match('~function b64url\(text\) \{.*?\n        \}~s', $script, $m))->toBe(1);
    expect($m[0])->toContain('wellFormed(');
    // No lookbehind, no \u{...} escape, no unicode flag: older Safari fails to parse them.
    expect($script)->not->toContain('(?<')->not->toContain('\u{');
});

it('keeps an unsent previous report until a send of it succeeds', function () {
    $script = reporterScript($this->get('/login')->getContent());

    expect($script)->toContain('previousSent');
    expect(mb_substr_count($script, 'getItem('))->toBe(1);
});

it('reports whether the resource timing buffer filled up, after raising its size', function () {
    $script = reporterScript($this->get('/login')->getContent());

    expect($script)->toContain('setResourceTimingBufferSize(1000)')->toContain('resourcetimingbufferfull')->toContain('rtFull');
});

it('marks a report delivered once every request of its send got a 204, and does not attach a delivered report as previous', function () {
    $script = reporterScript($this->get('/login')->getContent());

    expect($script)->toContain('.sent = true')->toContain('.sent === true');
});

it('counts a visitor\'s public page as mounted, in the snapshot and in the choice of probes', function () {
    $script = reporterScript($this->get('/')->getContent());

    // The server renders / and the game pages for a visitor and Vue never mounts there (#64): not a failed mount.
    expect(mb_substr_count($script, "D.querySelector('#app[data-v-app], #app > [data-public]')"))->toBe(2)
        ->and($script)->not->toContain("D.querySelector('#app[data-v-app]')");
});

it('has no reporter on the maintenance page', function () {
    // artisan down and up write and remove the shared storage/framework/down: never switch off a maintenance mode that was on.
    if (file_exists(storage_path('framework/down'))) {
        $this->markTestSkipped('maintenance mode is on');
    }

    $secret = Str::random(32);
    $this->artisan('down', ['--secret' => $secret])->assertSuccessful();

    try {
        $response = $this->get('/')->assertStatus(503);
        expect($response->getContent())->not->toContain('__diag')->not->toContain('<script');
    } finally {
        $this->artisan('up');
    }
});
