<?php

use App\Catalogue\Fetch\SitelinkCounts;

it('asks for the sitelinks of a list of items in one query', function () {
    expect(SitelinkCounts::query(['Q2', 'Q10']))
        ->toBe("#footy:sitelinks\nSELECT ?item ?sitelinks WHERE { VALUES ?item { wd:Q2 wd:Q10 } ?item wikibase:sitelinks ?sitelinks . }");
});

it('reads the counts by QID and skips a row whose item is not an entity URI', function () {
    expect(SitelinkCounts::counts([
        ['item' => ['value' => 'http://www.wikidata.org/entity/Q10'], 'sitelinks' => ['value' => '7']],
        ['item' => ['value' => 'http://www.wikidata.org/entity/statement/Q10-abc'], 'sitelinks' => ['value' => '9']],
        ['item' => ['value' => 'http://www.wikidata.org/entity/Q2'], 'sitelinks' => ['value' => '0']],
    ]))->toBe(['Q10' => 7, 'Q2' => 0]);
});
