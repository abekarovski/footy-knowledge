<?php

// The content pack (database/content), the catalogue snapshot (database/catalogue), the Wikidata requests of
// content:sync --check-qids, content:draft-* and catalogue:fetch, and the generated Associations, Connections and Step
// by Step puzzles.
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
    // answer below min_sitelinks gets no puzzle; its difficulty is 1 (easy) plus the number of tiers its rating is below
    // (the rating is its own sitelinks, but see stadium).
    'step_by_step' => [
        'min_sitelinks' => ['player' => 60, 'club' => 50, 'nation' => 60, 'stadium' => 45, 'competition' => 80],
        'tiers' => ['player' => [80, 65], 'club' => [100, 70], 'nation' => [90, 75], 'stadium' => [70, 50], 'competition' => [100, 80]],
        // No puzzle holds more clues of one type than this.
        'max_per_type' => 2,
        // A stadium is rated by the lower of its own count and the count of its best known home club.
        'stadium' => ['rate_by_home_club' => true],
        // A person is an answer when the career reaches career_from (the latest end year of a spell, the start year of
        // an open one) and the person has a spell at a club that played a match of a competition of
        // club_competition_types (backed values of CompetitionType) or min_caps caps in one national team spell; a
        // person with any_era_sitelinks or more is one in any era.
        'player' => ['career_from' => 2000, 'min_caps' => 30, 'club_competition_types' => ['league', 'continental'], 'any_era_sitelinks' => 90],
    ],
];
