<?php

use App\Catalogue\Fetch\CountryClasses;

/*
 * The root classes a nation must be an instance of, through P279*, and the query that asks for them. The labels were
 * read from Wikidata on 2026-12-02; the sets of nations each root keeps are in the "Known gaps" of
 * database/catalogue/README.md.
 */

it('names the five root classes with the English label Wikidata gives them', function () {
    expect(CountryClasses::ROOTS)->toBe([
        'Q6256' => 'country',
        'Q3624078' => 'sovereign state',
        'Q3024240' => 'historical country',
        'Q7275' => 'state',
        'Q161243' => 'dependent territory',
    ]);
});

it('asks for the nations whose P31 reaches a root class through P279*, one query for every nation given', function () {
    expect(CountryClasses::query(['Q165199', 'Q145']))->toBe(
        'SELECT DISTINCT ?item WHERE { VALUES ?item { wd:Q165199 wd:Q145 } '
        .'VALUES ?class { wd:Q6256 wd:Q3624078 wd:Q3024240 wd:Q7275 wd:Q161243 } ?item wdt:P31/wdt:P279* ?class . }',
    );
});

it('reads the nations of a root class from the item column of the answer rows', function () {
    $rows = [
        ['item' => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/Q145']],
        ['item' => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/Q21']],
        ['item' => ['type' => 'literal', 'value' => 'Q9999']],
    ];

    expect(CountryClasses::members($rows))->toBe(['Q145' => true, 'Q21' => true]);
});
