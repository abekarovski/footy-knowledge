<?php

namespace App\Catalogue\Fetch;

use App\Content\Drafting\WikidataItems;

/**
 * The Wikidata sitelink count of an item (how many wikis have a page for it), the measure of its popularity that every
 * entity line of the snapshot carries as `sitelinks`. wbgetentities gives the catalogue fetch no sitelinks, so the
 * counts come from SPARQL, one query per CatalogueFetcher::LOOKUP_BATCH items.
 */
final class SitelinkCounts
{
    /**
     * The query for the counts of the items: the columns `?item` and `?sitelinks`.
     *
     * @param  list<string>  $qids
     */
    public static function query(array $qids): string
    {
        $values = implode(' ', array_map(fn (string $qid) => "wd:{$qid}", $qids));

        return "#footy:sitelinks\nSELECT ?item ?sitelinks WHERE { VALUES ?item { {$values} } ?item wikibase:sitelinks ?sitelinks . }";
    }

    /**
     * The count of each item of the answer rows, by QID; a row without an item or a whole number is left out.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int>
     */
    public static function counts(array $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $qid = WikidataItems::qids([$row], 'item')[0] ?? null;
            $count = $row['sitelinks']['value'] ?? null;
            if ($qid !== null && is_string($count) && preg_match('/^\d+$/', $count) === 1) {
                $counts[$qid] = (int) $count;
            }
        }

        return $counts;
    }
}
