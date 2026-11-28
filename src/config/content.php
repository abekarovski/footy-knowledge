<?php

// The content pack (database/content) and the Wikidata requests of content:sync --check-qids and content:draft-*.
return [
    'path' => database_path('content'),
    'drafts_path' => database_path('content/drafts'),
    'cache_path' => storage_path('app/content-cache'),
    // When not empty, every item needs a source on one of these domains or a subdomain of one.
    'primary_domains' => [],
    // A facts_as_of older than this many days is a warning.
    'stale_after_days' => 90,
    // Wikimedia asks automated clients for a contact in the User-Agent; set it in docker/env/artisan.env.
    'contact_email' => env('CONTENT_CONTACT_EMAIL', ''),
    'user_agent' => 'FootyKnowledge/1.0 ('.env('CONTENT_CONTACT_EMAIL', '').')',
];
