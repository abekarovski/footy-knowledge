<?php

use App\Catalogue\Fetch\SitelinkCounts;

/*
 * The query for the sitelink counts of a batch of items, and how its answer rows read.
 */

it('asks for the sitelink count of every item given, one query for all of them', function () {
    expect(SitelinkCounts::query(['Q615', 'Q9617']))->toBe(
        "#footy:sitelinks\nSELECT ?item ?sitelinks WHERE { VALUES ?item { wd:Q615 wd:Q9617 } ?item wikibase:sitelinks ?sitelinks . }",
    );
});

it('reads the count of each item from the answer rows', function () {
    // The row shape query.wikidata.org answered on 2026-12-04.
    $row = fn (string $qid, string $count) => [
        'item' => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/'.$qid],
        'sitelinks' => ['datatype' => 'http://www.w3.org/2001/XMLSchema#integer', 'type' => 'literal', 'value' => $count],
    ];

    expect(SitelinkCounts::counts([$row('Q21', '328'), $row('Q615', '228'), $row('Q9617', '0')]))
        ->toBe(['Q21' => 328, 'Q615' => 228, 'Q9617' => 0]);
});

it('leaves out a row without an item or without a whole number', function () {
    $item = fn (string $qid) => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/'.$qid];

    expect(SitelinkCounts::counts([
        ['item' => $item('Q1')],
        ['sitelinks' => ['value' => '5']],
        ['item' => ['type' => 'literal', 'value' => 'Q2'], 'sitelinks' => ['value' => '5']],
        ['item' => $item('Q3'), 'sitelinks' => ['value' => 'many']],
        ['item' => $item('Q4'), 'sitelinks' => ['value' => '-1']],
        ['item' => $item('Q5'), 'sitelinks' => ['value' => '7']],
    ]))->toBe(['Q5' => 7])
        ->and(SitelinkCounts::counts([]))->toBe([]);
});
