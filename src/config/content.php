<?php

// The content pack (database/content), the catalogue snapshot (database/catalogue), the Wikidata requests of
// content:sync --check-qids, content:draft-* and catalogue:fetch, and the generated Connections and Step by Step
// puzzles.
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
    // The Connections puzzles generated from the catalogue tables (App\Content\Generation).
    'connections' => [
        // The Wikidata sitelinks a player or a club needs to be asked about.
        'min_sitelinks' => 30,
        // The puzzles to make of every category, the winners one aside,
        'per_category' => 100,
        // and of every competition with enough distinct winners.
        'per_competition' => 15,
        // The sitelinks the 4th least known pair of a puzzle needs for difficulty 1, 2, 3 and 4; below the last, 5.
        'difficulty' => [100, 70, 50, 35],
        // Catalogue facts known to be wrong, by Wikidata QID: no generated puzzle rests on them. Only the fact is left
        // out, the entities stay in every other pair.
        'excluded' => [
            // Titles: an edition and the winner the catalogue gives it.
            'honours' => [
                // 1992-93 Ligue 1, Olympique de Marseille: the title was stripped and not awarded.
                // https://en.wikipedia.org/wiki/1992%E2%80%9393_French_Division_1
                ['edition' => 'Q1231072', 'winner' => 'Q132885'],
            ],
            // Founding years: club => the wrong year. Once the catalogue gives another year, it is used.
            'founded_years' => [
                // Torino FC: 2005 is the re-registration, the club was founded in 1906.
                // https://en.wikipedia.org/wiki/Torino_FC
                'Q2768' => 2005,
            ],
        ],
    ],
    // The directory of the generated Step by Step puzzles (step-by-step-generated.json): content:generate-step-by-step
    // writes the file, db:seed syncs it.
    'generated_path' => database_path('content'),
    // The generated Step by Step puzzles, by kind of answer, in Wikidata sitelinks (popularity, entities.sitelinks): an
    // answer below min_sitelinks gets no puzzle; its difficulty is 1 (easy) plus the number of tiers it is below.
    'step_by_step' => [
        'min_sitelinks' => ['player' => 50, 'club' => 50, 'nation' => 60, 'stadium' => 30, 'competition' => 80],
        'tiers' => ['player' => [100, 70], 'club' => [100, 70], 'nation' => [90, 75], 'stadium' => [60, 45], 'competition' => [100, 80]],
    ],
];
