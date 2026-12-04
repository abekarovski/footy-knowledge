<?php

namespace App\Catalogue\Fetch;

use RuntimeException;

/**
 * The Wikidata sitelink count of an item (the number of wikis with a page about it), the popularity measure of the
 * snapshot: the SPARQL query for the counts of a batch of items, the reading of its answer, and the `sitelinks` of a
 * snapshot line, read and written as text so that no other byte of the line changes. Pure.
 */
final class SitelinkCounts
{
    /** `sitelinks` as the last key of a line, with a whole number or null. */
    private const string LAST_KEY = '/,"sitelinks":(?:\d+|null)\}\z/';

    /**
     * The query for the counts of the items; its first line is a comment that marks it.
     *
     * @param  list<string>  $qids
     */
    public static function query(array $qids): string
    {
        $values = implode(' ', array_map(fn (string $qid) => "wd:{$qid}", $qids));

        return "#footy:sitelinks\nSELECT ?item ?sitelinks WHERE { VALUES ?item { {$values} } ?item wikibase:sitelinks ?sitelinks . }";
    }

    /**
     * The counts of the result rows of query(), by QID. A row whose item is no entity URI or whose count is no whole
     * number is left out.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int>
     */
    public static function counts(array $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $item = $row['item']['value'] ?? null;
            $count = $row['sitelinks']['value'] ?? null;
            if (is_string($item) && preg_match('#^http://www\.wikidata\.org/entity/(Q[1-9]\d*)$#', $item, $m) === 1
                && is_string($count) && ctype_digit($count)) {
                $counts[$m[1]] = (int) $count;
            }
        }

        return $counts;
    }

    /**
     * The QID of an entity line whose sitelinks withCount() can write.
     *
     * @throws RuntimeException when the line is not a JSON object with a QID `qid` that ends in "}", or holds
     *                          `sitelinks` anywhere but as its last key with a whole number or null
     */
    public static function lineQid(string $line): string
    {
        $row = json_decode($line, true);
        $qid = is_array($row) ? ($row['qid'] ?? null) : null;
        if (! str_ends_with($line, '}') || ! is_string($qid) || preg_match('/^Q[1-9]\d*\z/', $qid) !== 1) {
            throw new RuntimeException('not a JSON object with a qid');
        }
        if (array_key_exists('sitelinks', $row) && preg_match(self::LAST_KEY, $line) !== 1) {
            throw new RuntimeException('sitelinks is not the last key, a whole number or null');
        }

        return $qid;
    }

    /** A line lineQid() accepts with $count as its `sitelinks`, the last key: replaced, or added when it has none. */
    public static function withCount(string $line, int $count): string
    {
        $open = preg_match(self::LAST_KEY, $line) === 1
            ? (string) preg_replace(self::LAST_KEY, '', $line)
            : mb_substr($line, 0, -1);

        return $open.',"sitelinks":'.$count.'}';
    }
}
