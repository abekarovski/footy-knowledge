<?php

namespace App\Catalogue\Fetch;

use App\Content\Drafting\WikidataItems;

/**
 * The sitelink count of the items of the snapshot (the number of Wikimedia pages about an item, its popularity): the
 * SPARQL query the fetch asks, LOOKUP_BATCH items at a time, and the reader of its rows. The leading comment names the
 * query in the saved answers of a run.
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
     * The counts of the answer rows by QID; a row whose item is no entity URI or whose count is no whole number is
     * left out.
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
            if ($qid !== null && is_string($count) && ctype_digit($count)) {
                $counts[$qid] = (int) $count;
            }
        }

        return $counts;
    }
}
