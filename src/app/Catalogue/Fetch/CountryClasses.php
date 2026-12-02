<?php

namespace App\Catalogue\Fetch;

use App\Content\Drafting\WikidataItems;

/**
 * What makes a nation of nations.jsonl a country, state or territory and not a place, a city, a food or a magazine:
 * its P31 (instance of) is, through P279* (subclass of), one of ROOTS. Wikidata gives the nations of a person's P27
 * (citizenship), P1532 (country for sport) and a club's or stadium's P17 whatever the item is (Q165199 "chili pepper"
 * is a citizenship value, Q7003 Dijon and Q8810 Granada are communes), so the fetch asks this once for the nations
 * that have no FIFA code (CatalogueFetcher::nationRows()).
 *
 * The roots (English labels read on 2026-12-02), each needed by a nation the snapshot keeps:
 * - Q6256 country: England, Scotland, Wales and Northern Ireland (constituent country of the United Kingdom, a
 *   subclass), Greenland, the Faroe Islands.
 * - Q3624078 sovereign state, Q3024240 historical country: the Soviet Union, Yugoslavia, East Germany, the Russian
 *   Empire, the German Empire, the Kingdom of Italy.
 * - Q7275 state: Zanzibar (federated state), Cisleithania (federated state).
 * - Q161243 dependent territory: Puerto Rico, Guam, Bermuda, French Guiana, Mayotte, Réunion, French Polynesia.
 * Not roots: Q1048835 political territorial entity, Q56061 administrative territorial entity and Q15642541
 * human-geographic territorial entity (communes and municipalities are subclasses: Dijon, Granada), Q82794 region and
 * Q4835091 territory (nearly every item of the file is under them).
 */
final class CountryClasses
{
    /**
     * The root classes by QID, with their English labels.
     *
     * @var array<string, string>
     */
    public const array ROOTS = [
        'Q6256' => 'country',
        'Q3624078' => 'sovereign state',
        'Q3024240' => 'historical country',
        'Q7275' => 'state',
        'Q161243' => 'dependent territory',
    ];

    /**
     * The query for the items among $nations whose P31 reaches a root class through P279*: one column `?item`.
     *
     * @param  list<string>  $nations
     */
    public static function query(array $nations): string
    {
        $values = implode(' ', array_map(fn (string $qid) => "wd:{$qid}", $nations));
        $classes = implode(' ', array_map(fn (string $qid) => "wd:{$qid}", array_keys(self::ROOTS)));

        return "SELECT DISTINCT ?item WHERE { VALUES ?item { {$values} } VALUES ?class { {$classes} } ?item wdt:P31/wdt:P279* ?class . }";
    }

    /**
     * The QIDs of the `item` column of the answer rows.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, true>
     */
    public static function members(array $rows): array
    {
        return array_fill_keys(WikidataItems::qids($rows, 'item'), true);
    }
}
