<?php

// The link preview card of issue #65 (og:image and twitter:image of the public pages): a PNG of exactly 1200 x 630,
// rendered by src/e2e/tools/og-card.ts and committed. nginx serves it; the HTTP answer is checked in e2e/seo.spec.ts.

it('ships the preview card as a 1200 x 630 PNG', function () {
    $path = public_path('images/og-card.png');

    expect($path)->toBeFile();

    $size = getimagesizefromstring((string) file_get_contents($path));

    expect($size)->not->toBeFalse()
        ->and($size[0])->toBe(1200)
        ->and($size[1])->toBe(630)
        ->and($size[2])->toBe(IMAGETYPE_PNG);
});
