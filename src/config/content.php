<?php

// The content pack (database/content), the catalogue snapshot (database/catalogue) and the Wikidata requests of
// content:sync --check-qids, content:draft-* and catalogue:fetch.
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
];
