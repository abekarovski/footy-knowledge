<?php

use App\Catalogue\Fetch\SitelinkCounts;

it('asks for the sitelink counts of the QIDs in one marked query', function () {
    expect(SitelinkCounts::query(['Q2', 'Q10']))
        ->toBe("#footy:sitelinks\nSELECT ?item ?sitelinks WHERE { VALUES ?item { wd:Q2 wd:Q10 } ?item wikibase:sitelinks ?sitelinks . }");
});

it('reads the counts by QID and skips an item that is not an entity URI', function () {
    expect(SitelinkCounts::counts([
        ['item' => ['value' => 'http://www.wikidata.org/entity/Q10'], 'sitelinks' => ['value' => '7']],
        ['item' => ['value' => 'http://www.wikidata.org/entity/statement/Q11-abc'], 'sitelinks' => ['value' => '9']],
    ]))->toBe(['Q10' => 7]);
});

it('skips a row without a whole number of sitelinks', function (array $row) {
    expect(SitelinkCounts::counts([$row]))->toBe([]);
})->with([
    'no sitelinks' => [['item' => ['value' => 'http://www.wikidata.org/entity/Q10']]],
    'no item' => [['sitelinks' => ['value' => '7']]],
    'not a number' => [['item' => ['value' => 'http://www.wikidata.org/entity/Q10'], 'sitelinks' => ['value' => 'many']]],
]);

it('adds or replaces sitelinks as the last key of a line and changes nothing else', function (string $line, string $expected) {
    expect(SitelinkCounts::lineQid($line))->toBe('Q10')
        ->and(SitelinkCounts::withCount($line, 12))->toBe($expected);
})->with([
    'no count yet' => ['{"qid":"Q10","name":"A"}', '{"qid":"Q10","name":"A","sitelinks":12}'],
    'a count' => ['{"qid":"Q10","name":"A","sitelinks":228}', '{"qid":"Q10","name":"A","sitelinks":12}'],
    'a null count' => ['{"qid":"Q10","name":"A","sitelinks":null}', '{"qid":"Q10","name":"A","sitelinks":12}'],
    'a nested end' => ['{"qid":"Q10","spells":[{"team":"Q2","sitelinks":5}]}', '{"qid":"Q10","spells":[{"team":"Q2","sitelinks":5}],"sitelinks":12}'],
    'a nested object at the end' => ['{"qid":"Q10","winner":{"sitelinks":5}}', '{"qid":"Q10","winner":{"sitelinks":5},"sitelinks":12}'],
    'bytes a re-encoding would change' => ['{"qid": "Q10", "name": "Japán \/ Ä", "area": 1.50}', '{"qid": "Q10", "name": "Japán \/ Ä", "area": 1.50,"sitelinks":12}'],
    'a name that looks like the key' => ['{"qid":"Q10","name":",\"sitelinks\":5}"}', '{"qid":"Q10","name":",\"sitelinks\":5}","sitelinks":12}'],
]);

it('refuses a line it cannot rewrite', function (string $line, string $why) {
    expect(fn () => SitelinkCounts::lineQid($line))->toThrow(RuntimeException::class, $why);
})->with([
    'empty' => ['', 'not a JSON object with a qid'],
    'not JSON' => ['{"qid":"Q10"', 'not a JSON object with a qid'],
    'a list' => ['["Q10"]', 'not a JSON object with a qid'],
    'no qid' => ['{"name":"A"}', 'not a JSON object with a qid'],
    'no QID' => ['{"qid":"10"}', 'not a JSON object with a qid'],
    'a carriage return' => ["{\"qid\":\"Q10\"}\r", 'not a JSON object with a qid'],
    'sitelinks before another key' => ['{"qid":"Q10","sitelinks":3,"name":"A"}', 'sitelinks is not the last key, a whole number or null'],
    'sitelinks as text' => ['{"qid":"Q10","sitelinks":"3"}', 'sitelinks is not the last key, a whole number or null'],
]);
