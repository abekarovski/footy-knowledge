<?php

use App\Content\Wikidata\MissingContactException;
use App\Content\Wikidata\WikidataClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->cacheDir = storage_path('framework/testing/content-cache-'.Str::random(10));
    config([
        'content.contact_email' => 'content@example.org',
        'content.user_agent' => 'FootyKnowledge/1.0 (content@example.org)',
        'content.cache_path' => $this->cacheDir,
    ]);
    Http::preventStrayRequests();
});

afterEach(function () {
    File::deleteDirectory($this->cacheDir);
});

/**
 * Answers wbgetentities with a minimal entity per requested id (lastrevid 1000 + numeric id, plus $bumps[QID]); Q404 is
 * missing. A props=info request gets only the info fields, as Wikidata answers it.
 *
 * @param  ArrayObject<string, int>|null  $bumps
 */
function fakeWbgetentities(?ArrayObject $bumps = null): void
{
    Http::fake(['https://www.wikidata.org/w/api.php*' => function (Request $request) use ($bumps) {
        $entities = [];
        foreach (explode('|', (string) $request['ids']) as $qid) {
            $revision = 1000 + (int) mb_substr($qid, 1) + ($bumps[$qid] ?? 0);
            $entities[$qid] = match (true) {
                $qid === 'Q404' => ['id' => $qid, 'missing' => ''],
                $request['props'] === 'info' => ['pageid' => (int) mb_substr($qid, 1), 'ns' => 0, 'title' => $qid, 'lastrevid' => $revision, 'modified' => '2026-11-28T12:00:00Z', 'type' => 'item', 'id' => $qid],
                default => ['type' => 'item', 'id' => $qid, 'lastrevid' => $revision,
                    'labels' => ['en' => ['language' => 'en', 'value' => "Label {$qid} r{$revision}"]],
                    'aliases' => ['en' => [['language' => 'en', 'value' => "Alias {$qid}"]]],
                    'claims' => [], 'sitelinks' => []],
            };
        }

        return Http::response(['entities' => $entities, 'success' => 1]);
    }]);
}

/**
 * The wbgetentities requests sent so far, as [props, ids].
 *
 * @return list<array{string, list<string>}>
 */
function wbgetentitiesRequests(): array
{
    return collect(Http::recorded())->map(fn (array $pair) => $pair[0])
        ->filter(fn (Request $request) => str_starts_with($request->url(), 'https://www.wikidata.org/w/api.php'))
        ->map(fn (Request $request) => [(string) $request['props'], explode('|', (string) $request['ids'])])->values()->all();
}

it('fetches entities in requests of at most 50 ids, keyed by QID, with lastrevid', function () {
    fakeWbgetentities();
    $qids = array_map(fn (int $i) => "Q{$i}", range(1, 120));

    $entities = app(WikidataClient::class)->entities([...$qids, 'Q7']);

    expect(array_keys($entities))->toBe($qids)
        ->and($entities['Q7']['lastrevid'])->toBe(1007)
        ->and($entities['Q7']['labels']['en']['value'])->toBe('Label Q7 r1007')
        ->and($entities['Q7']['aliases']['en'][0]['value'])->toBe('Alias Q7');

    $sizes = collect(Http::recorded())->map(fn (array $pair) => count(explode('|', (string) $pair[0]['ids'])))->all();
    expect($sizes)->toBe([50, 50, 20]);
    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && $request['action'] === 'wbgetentities'
        && $request['format'] === 'json'
        && $request['props'] === 'labels|aliases|claims|sitelinks|info'
        && $request['languages'] === 'en');
});

it('leaves out entities Wikidata reports as missing', function () {
    fakeWbgetentities();

    expect(array_keys(app(WikidataClient::class)->entities(['Q1', 'Q404'])))->toBe(['Q1']);
});

it('keeps every fetched entity in the cache by QID and lastrevid', function () {
    fakeWbgetentities();

    app(WikidataClient::class)->entities(['Q5', 'Q404']);

    expect(File::files($this->cacheDir))->toHaveCount(1)
        ->and(json_decode(File::get("{$this->cacheDir}/Q5-1005.json"), true)['labels']['en']['value'])->toBe('Label Q5 r1005');
});

it('serves cached entities after one info request per 50 ids when their lastrevid is unchanged', function () {
    fakeWbgetentities();
    $qids = array_map(fn (int $i) => "Q{$i}", range(1, 60));
    $client = app(WikidataClient::class);

    $first = $client->entities($qids);
    $second = $client->entities($qids);

    $info = array_slice(wbgetentitiesRequests(), 2);
    expect($second)->toBe($first)
        ->and(array_keys($second))->toBe($qids)
        ->and(array_column($info, 0))->toBe(['info', 'info'])
        ->and(array_map(count(...), array_column($info, 1)))->toBe([50, 10]);
});

it('fetches again only the entities whose lastrevid is newer, and the ones not cached yet', function () {
    $bumps = new ArrayObject;
    fakeWbgetentities($bumps);
    $client = app(WikidataClient::class);
    $client->entities(['Q1', 'Q2', 'Q3']);
    $bumps['Q2'] = 5;

    $entities = $client->entities(['Q1', 'Q2', 'Q3', 'Q4']);

    expect(array_slice(wbgetentitiesRequests(), 1))->toBe([
        ['info', ['Q1', 'Q2', 'Q3']],
        ['labels|aliases|claims|sitelinks|info', ['Q2', 'Q4']],
    ])
        ->and(array_keys($entities))->toBe(['Q1', 'Q2', 'Q3', 'Q4'])
        ->and($entities['Q1']['labels']['en']['value'])->toBe('Label Q1 r1001')
        ->and($entities['Q2']['lastrevid'])->toBe(1007)
        ->and($entities['Q2']['labels']['en']['value'])->toBe('Label Q2 r1007')
        ->and(File::exists("{$this->cacheDir}/Q2-1007.json"))->toBeTrue();
});

it('leaves out a cached entity that Wikidata now reports as missing', function () {
    fakeWbgetentities();
    File::ensureDirectoryExists($this->cacheDir);
    File::put("{$this->cacheDir}/Q404-900.json", json_encode(['type' => 'item', 'id' => 'Q404', 'lastrevid' => 900]));

    expect(app(WikidataClient::class)->entities(['Q1', 'Q404']))->toHaveKeys(['Q1'])->not->toHaveKey('Q404')
        ->and(wbgetentitiesRequests())->toBe([
            ['info', ['Q404']],
            ['labels|aliases|claims|sitelinks|info', ['Q1']],
        ]);
});

it('keeps a redirected QID under the id asked for and serves it from the cache on the next run', function () {
    // A real wbgetentities answer for a redirected item (checked on 2026-11-28): keyed by the id asked for, with
    // the target's id, title and lastrevid and a redirects entry.
    Http::fake(['https://www.wikidata.org/w/api.php*' => function (Request $request) {
        $info = ['pageid' => 2, 'ns' => 0, 'title' => 'Q2', 'lastrevid' => 77, 'redirects' => ['from' => 'Q1', 'to' => 'Q2'], 'type' => 'item', 'id' => 'Q2'];

        return Http::response(['entities' => ['Q1' => $request['props'] === 'info' ? $info
            : [...$info, 'labels' => ['en' => ['language' => 'en', 'value' => 'Target']], 'claims' => [], 'sitelinks' => []]], 'success' => 1]);
    }]);
    $client = app(WikidataClient::class);

    $first = $client->entities(['Q1']);
    $second = $client->entities(['Q1']);

    expect(array_keys($first))->toBe(['Q1'])
        ->and($first['Q1']['redirects'])->toBe(['from' => 'Q1', 'to' => 'Q2'])
        ->and(File::exists("{$this->cacheDir}/Q1-77.json"))->toBeTrue()
        ->and($second)->toBe($first)
        ->and(wbgetentitiesRequests())->toBe([
            ['labels|aliases|claims|sitelinks|info', ['Q1']],
            ['info', ['Q1']],
        ]);
});

it('sends wbgetentities with a 30 s timeout and SPARQL with a 65 s timeout', function () {
    $timeouts = [];
    Http::fake(function (Request $request, array $options) use (&$timeouts) {
        $timeouts[] = [parse_url($request->url(), PHP_URL_HOST), $options['timeout'] ?? null];

        return str_contains($request->url(), 'sparql')
            ? Http::response(['results' => ['bindings' => []]])
            : Http::response(['entities' => ['Q1' => ['type' => 'item', 'id' => 'Q1', 'lastrevid' => 1]]]);
    });
    $client = app(WikidataClient::class);

    $client->entities(['Q1']);
    $client->entities(['Q1']);
    $client->sparql('SELECT ?item WHERE { ?item wdt:P31 wd:Q5 } LIMIT 1');

    expect($timeouts)->toBe([
        ['www.wikidata.org', 30],
        ['www.wikidata.org', 30],
        ['query.wikidata.org', 65],
    ]);
});

it('returns the SPARQL result bindings', function () {
    $bindings = [['item' => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/Q1']]];
    Http::fake(['https://query.wikidata.org/sparql*' => Http::response(['head' => ['vars' => ['item']], 'results' => ['bindings' => $bindings]])]);

    expect(app(WikidataClient::class)->sparql('SELECT ?item WHERE { ?item wdt:P31 wd:Q5 } LIMIT 1'))->toBe($bindings);
    Http::assertSent(fn (Request $request) => $request['query'] === 'SELECT ?item WHERE { ?item wdt:P31 wd:Q5 } LIMIT 1'
        && $request['format'] === 'json');
});

it('sends the configured User-Agent with every Wikidata request', function () {
    fakeWbgetentities();
    Http::fake(['https://query.wikidata.org/sparql*' => Http::response(['results' => ['bindings' => []]])]);

    $client = app(WikidataClient::class);
    $client->entities(array_map(fn (int $i) => "Q{$i}", range(1, 60)));
    $client->entities(array_map(fn (int $i) => "Q{$i}", range(1, 60)));
    $client->sparql('SELECT ?item WHERE { ?item wdt:P31 wd:Q5 } LIMIT 1');

    // 2 full requests, 2 info requests for the cached ones, 1 SPARQL query
    expect(Http::recorded())->toHaveCount(5);
    foreach (Http::recorded() as [$request]) {
        expect($request->header('User-Agent'))->toBe(['FootyKnowledge/1.0 (content@example.org)']);
    }
});

it('throws before any request when the contact e-mail is empty', function (string $call) {
    Http::fake();
    config(['content.contact_email' => '']);
    File::ensureDirectoryExists($this->cacheDir);
    File::put("{$this->cacheDir}/Q1-1001.json", json_encode(['type' => 'item', 'id' => 'Q1', 'lastrevid' => 1001]));
    $client = app(WikidataClient::class);

    expect(fn () => $call === 'entities' ? $client->entities(['Q1']) : $client->sparql('SELECT ?item WHERE {}'))
        ->toThrow(MissingContactException::class, 'CONTENT_CONTACT_EMAIL');
    Http::assertNothingSent();
})->with(['entities', 'sparql']);

it('throws on a wbgetentities error response', function () {
    Http::fake(['https://www.wikidata.org/w/api.php*' => Http::response(['error' => ['code' => 'no-such-entity', 'info' => 'Could not find an entity']])]);

    expect(fn () => app(WikidataClient::class)->entities(['Q1']))->toThrow(RuntimeException::class, 'no-such-entity');
});
