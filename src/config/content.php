<?php

// The content pack (database/content), the catalogue snapshot (database/catalogue) and the Wikidata requests of
// content:sync --check-qids, content:draft-* and catalogue:fetch.
return [
    'path' => database_path('content'),
    'drafts_path' => database_path('content/drafts'),
    'cache_path' => storage_path('app/content-cache'),
    // When not empty, every hand-written item needs a source on one of these domains or a subdomain of one (generated
    // items cite catalogue sources and are not held to it).
    'primary_domains' => [],
    // A facts_as_of older than this many days is a warning.
    'stale_after_days' => 90,
    // Wikimedia asks automated clients for a contact in the User-Agent: FootyKnowledge/1.0 (<contact>). The contact is
    // contact_email when set (CONTENT_CONTACT_EMAIL in docker/env/artisan.env), else contact_url.
    'contact_email' => env('CONTENT_CONTACT_EMAIL', ''),
    'contact_url' => 'https://github.com/abekarovski/footy-knowledge',
    // The committed Wikidata catalogue snapshot catalogue:fetch writes and catalogue:sync loads.
    'catalogue_path' => database_path('catalogue'),
    // content:generate-associations (database/content/README.md, "Generated items").
    'associations' => [
        // Sitelinks an answer, a link entity and every entity a clue names need.
        'min_sitelinks' => 30,
        // The lowest sitelinks of a puzzle's answers and link entities: 60 or more is difficulty 1, 40 or more 2, else 3.
        'difficulty' => [60, 40],
        // Puzzles per link kind, and per anchor (club, nation, squad, year, ...) of a kind.
        'caps' => [
            'club' => 300, 'nation-players' => 100, 'nation-clubs' => 60, 'nation-stadiums' => 20, 'winners' => 22,
            'squad' => 50, 'born' => 100, 'two-clubs' => 150, 'founded' => 50, 'shirt' => 100,
        ],
        'per_anchor' => [
            'club' => 3, 'nation-players' => 3, 'nation-clubs' => 3, 'nation-stadiums' => 3, 'winners' => 6,
            'squad' => 3, 'born' => 2, 'two-clubs' => 1, 'founded' => 2, 'shirt' => 2,
        ],
    ],
];
