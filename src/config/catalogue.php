<?php

// The importers of the catalogue snapshot (database/catalogue): catalogue:fetch --source=<key>.
//
// The allowlist of sources the catalogue may be fetched from. The database stays fully CC0: only sources whose licence
// allows commercial use and redistribution are on it, each with the licence checked at the source (Wikidata's data
// licence page, `gh api repos/<repo>/license` for the GitHub repositories, on 2026-12-01). Any other --source
// (football-data, transfermarkt, ...) is refused before a request is made. The keys equal the cases of
// App\Enums\FactSource.
return [
    'sources' => [
        'wikidata' => [
            'licence' => 'CC0-1.0',
            // "All structured data from the main and property namespace is available under the Creative Commons CC0
            // License" (api.php?action=query&meta=siteinfo&siprop=rightsinfo).
            'licence_url' => 'https://www.wikidata.org/wiki/Wikidata:Copyright',
        ],
        'openfootball' => [
            'licence' => 'CC0-1.0',
            'licence_url' => 'https://github.com/openfootball/football.json/blob/master/LICENSE.md',
            // Every repository the importer reads, each CC0-1.0 on GitHub.
            'repos' => [
                'openfootball/football.json' => 'https://github.com/openfootball/football.json/blob/master/LICENSE.md',
                'openfootball/england' => 'https://github.com/openfootball/england/blob/master/LICENSE.md',
                'openfootball/worldcup' => 'https://github.com/openfootball/worldcup/blob/master/LICENSE.md',
                'openfootball/worldcup.json' => 'https://github.com/openfootball/worldcup.json/blob/master/LICENSE.md',
                'openfootball/euro' => 'https://github.com/openfootball/euro/blob/master/LICENSE.md',
                'openfootball/champions-league' => 'https://github.com/openfootball/champions-league/blob/master/LICENSE.md',
            ],
        ],
        'martj42' => [
            'licence' => 'CC0-1.0',
            'licence_url' => 'https://github.com/martj42/international_results/blob/master/LICENSE',
            'repos' => [
                'martj42/international_results' => 'https://github.com/martj42/international_results/blob/master/LICENSE',
            ],
        ],
    ],

    // The raw data of each fetch run (SPARQL answers, items.json, candidates.jsonl): <runs_path>/<Ymd-His>/<source>/.
    // Never under database/catalogue; storage/app/.gitignore keeps it out of git.
    'runs_path' => storage_path('app/catalogue-runs'),
];
