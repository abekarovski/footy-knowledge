<?php

// The content pack (database/content), the generated puzzles, the catalogue snapshot (database/catalogue) and the
// Wikidata requests of content:sync --check-qids, content:draft-* and catalogue:fetch.
return [
    'path' => database_path('content'),
    'drafts_path' => database_path('content/drafts'),
    'cache_path' => storage_path('app/content-cache'),
    // When not empty, every item needs a source on one of these domains or a subdomain of one.
    'primary_domains' => [],
    // A facts_as_of older than this many days is a warning.
    'stale_after_days' => 90,
    // Wikimedia asks automated clients for a contact in the User-Agent: FootyKnowledge/1.0 (<contact>). The contact is
    // contact_email when set (CONTENT_CONTACT_EMAIL in docker/env/artisan.env), else contact_url.
    'contact_email' => env('CONTENT_CONTACT_EMAIL', ''),
    'contact_url' => 'https://github.com/abekarovski/footy-knowledge',
    // The committed Wikidata catalogue snapshot catalogue:fetch writes and catalogue:sync loads.
    'catalogue_path' => database_path('catalogue'),
    // The directory of the generated Step by Step puzzles (step-by-step-generated.json): content:generate-step-by-step
    // writes the file, db:seed syncs it.
    'generated_path' => database_path('content'),
    // The generated Step by Step puzzles, by kind of answer, in Wikidata sitelinks (popularity, sitelinks.jsonl of
    // catalogue_path; a QID without a line counts 0): an answer below min_sitelinks gets no puzzle; its difficulty is
    // 1 (easy) plus the number of tiers it is below.
    'step_by_step' => [
        'min_sitelinks' => ['player' => 50, 'club' => 50, 'nation' => 60, 'stadium' => 30, 'competition' => 80],
        'tiers' => ['player' => [100, 70], 'club' => [100, 70], 'nation' => [90, 75], 'stadium' => [60, 45], 'competition' => [100, 80]],
    ],
];
