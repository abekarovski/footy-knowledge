<?php

use App\Content\Wikidata\RawAnswers;
use App\Content\Wikidata\WikidataClient;
use App\Content\Wikidata\WikidataException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->cacheDir = storage_path('framework/testing/content-cache-'.Str::random(10));
    config([
        'content.contact_email' => 'content@example.org',
        'content.cache_path' => $this->cacheDir,
    ]);
    Http::preventStrayRequests();
    Sleep::fake();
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

/** The WikidataException $call throws; fails the test when it throws nothing or another exception. */
function wikidataFailure(Closure $call): WikidataException
{
    try {
        $call();
    } catch (WikidataException $e) {
        return $e;
    }

    throw new PHPUnit\Framework\AssertionFailedError('No WikidataException was thrown.');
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

it('asks again for the ids an answer leaves out, neither returned nor reported missing', function () {
    // On 2026-11-29 a 50-id request for countries (about 2 MB each) came back with 41 of them and no word of the
    // other 9.
    Http::fake(['https://www.wikidata.org/w/api.php*' => function (Request $request) {
        $entities = [];
        foreach (array_slice(explode('|', (string) $request['ids']), 0, 20) as $qid) {
            $entities[$qid] = ['type' => 'item', 'id' => $qid, 'lastrevid' => 7, 'labels' => [], 'claims' => []];
        }

        return Http::response(['entities' => $entities, 'success' => 1]);
    }]);
    $qids = array_map(fn (int $i) => "Q{$i}", range(1, 50));

    expect(array_keys(app(WikidataClient::class)->entities($qids)))->toBe($qids);
    expect(collect(wbgetentitiesRequests())->map(fn (array $r) => count($r[1]))->all())->toBe([50, 30, 10]);
});

it('throws when an answer holds none of the ids asked for', function () {
    Http::fake(['https://www.wikidata.org/w/api.php*' => Http::response(['entities' => [], 'success' => 1])]);

    expect(fn () => app(WikidataClient::class)->entities(['Q1', 'Q2']))
        ->toThrow(WikidataException::class, 'Wikidata answered none of Q1|Q2');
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

it('counts an entity answered under another key as the id its redirects.from or id names, also on the info request', function (string $key, array $redirect) {
    // Wikidata keys a redirected id by the id asked for (checked on 2026-11-29 for Q105569833 -> Q19185717); an
    // answer keyed otherwise must not be taken for no answer and asked again, nor make the client throw.
    Http::fake(['https://www.wikidata.org/w/api.php*' => function (Request $request) use ($key, $redirect) {
        $entities = [];
        foreach (explode('|', (string) $request['ids']) as $qid) {
            $info = $qid === 'Q1'
                ? ['pageid' => 2, 'ns' => 0, 'title' => 'Q2', 'lastrevid' => 77, ...$redirect, 'type' => 'item', 'id' => $key === 'Q2' ? 'Q2' : 'Q1']
                : ['pageid' => 3, 'ns' => 0, 'title' => $qid, 'lastrevid' => 33, 'type' => 'item', 'id' => $qid];
            $entities[$qid === 'Q1' ? $key : $qid] = $request['props'] === 'info' ? $info
                : [...$info, 'labels' => ['en' => ['language' => 'en', 'value' => "Label {$qid}"]], 'claims' => [], 'sitelinks' => []];
        }

        return Http::response(['entities' => $entities, 'success' => 1]);
    }]);
    $client = app(WikidataClient::class);

    $first = $client->entities(['Q1', 'Q3']);
    $second = $client->entities(['Q1', 'Q3']);

    expect(array_keys($first))->toBe(['Q1', 'Q3'])
        ->and($first['Q1']['labels']['en']['value'])->toBe('Label Q1')
        ->and($first['Q1']['lastrevid'])->toBe(77)
        ->and(File::exists("{$this->cacheDir}/Q1-77.json"))->toBeTrue()
        ->and(File::exists("{$this->cacheDir}/{$key}-77.json"))->toBeFalse()
        ->and($second)->toBe($first)
        ->and(wbgetentitiesRequests())->toBe([
            ['labels|aliases|claims|sitelinks|info', ['Q1', 'Q3']],
            ['info', ['Q1', 'Q3']],
        ]);
})->with([
    'keyed by the redirect target, redirects.from the id asked for' => ['Q2', ['redirects' => ['from' => 'Q1', 'to' => 'Q2']]],
    'keyed by another key, id the id asked for' => ['Q1-other', []],
]);

it('throws when an answer holds only entities that match none of the ids asked for', function () {
    Http::fake(['https://www.wikidata.org/w/api.php*' => Http::response(['entities' => [
        'Q9' => ['type' => 'item', 'id' => 'Q9', 'lastrevid' => 9, 'labels' => [], 'claims' => []],
    ], 'success' => 1])]);

    expect(fn () => app(WikidataClient::class)->entities(['Q1', 'Q2']))
        ->toThrow(WikidataException::class, 'Wikidata answered none of Q1|Q2');
    expect(wbgetentitiesRequests())->toHaveCount(1)
        ->and(File::exists($this->cacheDir))->toBeFalse();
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

it('sends the contact e-mail in the User-Agent of every Wikidata request when it is set', function () {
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

it('sends the repo URL as the User-Agent contact when the contact e-mail is empty or blank', function (string $email) {
    fakeWbgetentities();
    Http::fake(['https://query.wikidata.org/sparql*' => Http::response(['results' => ['bindings' => []]])]);
    config(['content.contact_email' => $email]);

    $client = app(WikidataClient::class);
    $client->entities(['Q1']);
    $client->sparql('SELECT ?item WHERE { ?item wdt:P31 wd:Q5 } LIMIT 1');

    expect(Http::recorded())->toHaveCount(2);
    foreach (Http::recorded() as [$request]) {
        expect($request->header('User-Agent'))->toBe(['FootyKnowledge/1.0 (https://github.com/abekarovski/footy-knowledge)']);
    }
})->with(['empty' => '', 'blank' => '  ']);

it('builds the User-Agent when the request is sent, from the contact configured at that moment', function () {
    fakeWbgetentities();
    $client = app(WikidataClient::class);

    config(['content.contact_email' => '']);
    $client->entities(['Q1']);
    config(['content.contact_email' => 'other@example.org']);
    $client->entities(['Q2']);

    expect(collect(Http::recorded())->map(fn (array $pair) => $pair[0]->header('User-Agent')[0])->all())->toBe([
        'FootyKnowledge/1.0 (https://github.com/abekarovski/footy-knowledge)',
        'FootyKnowledge/1.0 (other@example.org)',
    ]);
});

it('sends maxlag=5 with every wbgetentities request and not with SPARQL', function () {
    fakeWbgetentities();
    Http::fake(['https://query.wikidata.org/sparql*' => Http::response(['results' => ['bindings' => []]])]);
    $client = app(WikidataClient::class);

    $client->entities(['Q1']);
    $client->entities(['Q1']);
    $client->sparql('SELECT ?item WHERE { ?item wdt:P31 wd:Q5 } LIMIT 1');

    $recorded = collect(Http::recorded())->map(fn (array $pair) => $pair[0]);
    expect($recorded)->toHaveCount(3)
        ->and($recorded->map(function (Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);

            return [parse_url($r->url(), PHP_URL_HOST), $query['props'] ?? null, $query['maxlag'] ?? null];
        })->all())->toBe([
            ['www.wikidata.org', 'labels|aliases|claims|sitelinks|info', '5'],
            ['www.wikidata.org', 'info', '5'],
            ['query.wikidata.org', null, null],
        ]);
});

/** One wbgetentities answer for Q1 with lastrevid 7. */
function q1Response(string $qid = 'Q1'): array
{
    return ['entities' => [$qid => ['type' => 'item', 'id' => $qid, 'lastrevid' => 7, 'labels' => ['en' => ['language' => 'en', 'value' => 'One']]]], 'success' => 1];
}

/** The maxlag error as wbgetentities sends it (HTTP 200), recorded on 2026-11-29 with maxlag=-1. */
function maxlagResponse(): array
{
    return ['error' => ['code' => 'maxlag', 'info' => 'Waiting for 10.64.16.201: 0.261052 seconds lagged.', 'host' => '10.64.16.201', 'lag' => 0.261052, 'type' => 'db',
        '*' => 'See https://www.wikidata.org/w/api.php for API usage.'], 'servedby' => 'mw-api-ext.eqiad.main-5568b69db8-cnrdd'];
}

/**
 * A SPARQL answer cut off at the query service's 60 s limit: HTTP 200, the start of the JSON, then the stack trace
 * (as query.wikidata.org sent it on 2026-11-29, shortened).
 */
function truncatedSparqlBody(): string
{
    return '{"head":{"vars":["item"]},"results":{"bindings":[{"item":{"type":"uri","value":"http://www.wikidata.org/entity/Q1"}},'
        ."\n{\"item\":{\"type\":\"uri\",\"value\":\"http://www.wikidata.org/entity/Q2\"}}SPARQL-QUERY: queryStr=SELECT ?item WHERE {}\n"
        ."java.util.concurrent.TimeoutException\n\tat java.util.concurrent.FutureTask.get(FutureTask.java:205)\n";
}

describe('retries and pacing', function () {
    beforeEach(function () {
        Carbon::setTestNow('2026-11-29 12:00:00');
        // Sleeping moves the frozen clock, so the pacing sees the time a retry waited.
        Sleep::fake(syncWithCarbon: true);
    });

    it('waits the Retry-After seconds of a 429 and retries', function () {
        Http::fakeSequence('https://www.wikidata.org/w/api.php*')
            ->push('Too many requests', 429, ['Retry-After' => '7'])
            ->push(q1Response());

        $entities = app(WikidataClient::class)->entities(['Q1']);

        expect($entities['Q1']['lastrevid'])->toBe(7);
        Http::assertSentCount(2);
        Sleep::assertSequence([Sleep::for(7)->seconds()]);
    });

    it('waits until the Retry-After HTTP date', function () {
        Http::fakeSequence('https://www.wikidata.org/w/api.php*')
            ->push('Too many requests', 429, ['Retry-After' => 'Sun, 29 Nov 2026 12:00:12 GMT'])
            ->push(q1Response());

        app(WikidataClient::class)->entities(['Q1']);

        Http::assertSentCount(2);
        Sleep::assertSequence([Sleep::for(12)->seconds()]);
    });

    it('waits a Retry-After of exactly 60 s', function (string $retryAfter) {
        Http::fakeSequence('https://www.wikidata.org/w/api.php*')
            ->push('Too many requests', 429, ['Retry-After' => $retryAfter])
            ->push(q1Response());

        expect(app(WikidataClient::class)->entities(['Q1']))->toHaveKey('Q1');
        Http::assertSentCount(2);
        Sleep::assertSequence([Sleep::for(60)->seconds()]);
    })->with([
        'seconds' => '60',
        'HTTP date' => 'Sun, 29 Nov 2026 12:01:00 GMT',
    ]);

    it('throws without waiting when the Retry-After asks for more than 60 s', function (int $status, array|string $body, string $retryAfter, int $seconds, string $reason) {
        Http::fakeSequence('https://www.wikidata.org/w/api.php*')
            ->push($body, $status, ['Retry-After' => $retryAfter])
            ->push(q1Response());

        expect(fn () => app(WikidataClient::class)->entities(['Q1']))
            ->toThrow(WikidataException::class, "Wikidata asked to wait {$seconds} s before the next attempt ({$reason}), more than the 60 s this client waits: try again later");
        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
    })->with([
        '429, seconds' => [429, 'Too many requests', '3600', 3600, 'HTTP 429'],
        '429, one second over' => [429, 'Too many requests', '61', 61, 'HTTP 429'],
        '503, HTTP date' => [503, 'Service unavailable', 'Sun, 29 Nov 2026 13:00:00 GMT', 3600, 'HTTP 503'],
        '502, seconds' => [502, 'Bad gateway', '90', 90, 'HTTP 502'],
        '504, HTTP date' => [504, 'Gateway timeout', 'Sun, 29 Nov 2026 12:05:00 GMT', 300, 'HTTP 504'],
        'maxlag, seconds' => [200, maxlagResponse(), '120', 120, 'maxlag'],
    ]);

    it('throws without waiting when the SPARQL endpoint asks for more than 60 s', function () {
        Http::fakeSequence('https://query.wikidata.org/sparql*')
            ->push('Too many requests', 429, ['Retry-After' => 'Sun, 29 Nov 2026 13:00:00 GMT'])
            ->push(['results' => ['bindings' => []]]);

        expect(fn () => app(WikidataClient::class)->sparql('SELECT ?item WHERE { ?item wdt:P31 wd:Q5 } LIMIT 1'))
            ->toThrow(WikidataException::class, 'Wikidata asked to wait 3600 s before the next attempt (HTTP 429), more than the 60 s this client waits: try again later');
        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
    });

    describe('the catalogue fetch client (patient)', function () {
        // The first real run (2026-12-01, 10 min 19 s) failed on a SPARQL answer HTTP 429 with Retry-After 120: the
        // fetch is a long local run, so it waits what the query service asks.
        it('waits a SPARQL 429 with Retry-After 120 and retries', function () {
            Http::fakeSequence('https://query.wikidata.org/sparql*')
                ->push('Too many requests', 429, ['Retry-After' => '120'])
                ->push(['results' => ['bindings' => [['item' => ['type' => 'literal', 'value' => 'x']]]]]);

            $rows = app(WikidataClient::class)->forCatalogueFetch()->sparql('SELECT ?item WHERE { ?item wdt:P31 wd:Q5 } LIMIT 1');

            expect($rows)->toHaveCount(1);
            Http::assertSentCount(2);
            Sleep::assertSequence([Sleep::for(120)->seconds()]);
        });

        it('waits a wbgetentities 429 with Retry-After 600, the limit', function () {
            Http::fakeSequence('https://www.wikidata.org/w/api.php*')
                ->push('Too many requests', 429, ['Retry-After' => '600'])
                ->push(q1Response());

            expect(app(WikidataClient::class)->forCatalogueFetch()->entities(['Q1']))->toHaveKey('Q1');
            Sleep::assertSequence([Sleep::for(600)->seconds()]);
        });

        it('still throws without waiting over its limit, with the same message format', function () {
            Http::fakeSequence('https://query.wikidata.org/sparql*')
                ->push('Too many requests', 429, ['Retry-After' => '601'])
                ->push(['results' => ['bindings' => []]]);

            expect(fn () => app(WikidataClient::class)->forCatalogueFetch()->sparql('SELECT ?item WHERE { ?item wdt:P31 wd:Q5 } LIMIT 1'))
                ->toThrow(WikidataException::class, 'Wikidata asked to wait 601 s before the next attempt (HTTP 429), more than the 600 s this client waits: try again later');
            Http::assertSentCount(1);
            Sleep::assertNeverSlept();
        });

        it('retries a request that is throttled again and again, 8 attempts in all', function () {
            $sequence = Http::fakeSequence('https://query.wikidata.org/sparql*');
            for ($i = 0; $i < 7; $i++) {
                $sequence->push('Too many requests', 429, ['Retry-After' => '120']);
            }
            $sequence->push(['results' => ['bindings' => []]]);

            expect(app(WikidataClient::class)->forCatalogueFetch()->sparql('SELECT ?item WHERE { ?item wdt:P31 wd:Q5 } LIMIT 1'))->toBe([]);
            Http::assertSentCount(8);
            Sleep::assertSleptTimes(7);
        });

        it('gives up on the 8th attempt', function () {
            Http::fake(['https://query.wikidata.org/sparql*' => Http::response('Too many requests', 429, ['Retry-After' => '120'])]);

            expect(fn () => app(WikidataClient::class)->forCatalogueFetch()->sparql('SELECT ?item WHERE { ?item wdt:P31 wd:Q5 } LIMIT 1'))
                ->toThrow(WikidataException::class, 'Wikidata request failed after 8 attempts: HTTP 429');
            Http::assertSentCount(8);
        });

        it('backs off 1, 2, 4, 8, 16, 32 and 64 s without a Retry-After', function () {
            $sequence = Http::fakeSequence('https://www.wikidata.org/w/api.php*');
            for ($i = 0; $i < 7; $i++) {
                $sequence->push('Service unavailable', 503);
            }
            $sequence->push(q1Response());

            app(WikidataClient::class)->forCatalogueFetch()->entities(['Q1']);

            Sleep::assertSequence(array_map(fn (int $s) => Sleep::for($s)->seconds(), [1, 2, 4, 8, 16, 32, 64]));
        });

        it('leaves the shared client with 60 s and 5 attempts', function () {
            $client = app(WikidataClient::class);
            $client->forCatalogueFetch();
            Http::fakeSequence('https://query.wikidata.org/sparql*')
                ->push('Too many requests', 429, ['Retry-After' => '120'])
                ->push(['results' => ['bindings' => []]]);

            expect(fn () => $client->sparql('SELECT ?item WHERE { ?item wdt:P31 wd:Q5 } LIMIT 1'))
                ->toThrow(WikidataException::class, 'more than the 60 s this client waits');
        });
    });

    it('backs off 1, 2 and 4 s when no Retry-After is sent', function () {
        Http::fakeSequence('https://www.wikidata.org/w/api.php*')
            ->push('Too many requests', 429)
            ->push('Too many requests', 429)
            ->push('Too many requests', 429)
            ->push(q1Response());

        expect(app(WikidataClient::class)->entities(['Q1']))->toHaveKey('Q1');
        Http::assertSentCount(4);
        Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(2)->seconds(), Sleep::for(4)->seconds()]);
    });

    it('retries a 503 and a maxlag error', function () {
        Http::fakeSequence('https://www.wikidata.org/w/api.php*')
            ->push('Service unavailable', 503)
            ->push(maxlagResponse(), 200, ['Retry-After' => '5'])
            ->push(q1Response());

        expect(app(WikidataClient::class)->entities(['Q1'])['Q1']['labels']['en']['value'])->toBe('One');
        Http::assertSentCount(3);
        Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(5)->seconds()]);
    });

    it('retries a gateway error like a 503, after the backoff or the Retry-After', function (int $status, string $body) {
        Http::fakeSequence('https://www.wikidata.org/w/api.php*')
            ->push($body, $status)
            ->push($body, $status, ['Retry-After' => '3'])
            ->push(q1Response());

        expect(app(WikidataClient::class)->entities(['Q1'])['Q1']['labels']['en']['value'])->toBe('One');
        Http::assertSentCount(3);
        Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(3)->seconds()]);
    })->with([
        '502' => [502, 'Bad gateway'],
        '504' => [504, 'Gateway timeout'],
    ]);

    it('retries a gateway error from the SPARQL endpoint', function (int $status, string $body) {
        $bindings = [['item' => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/Q1']]];
        Http::fakeSequence('https://query.wikidata.org/sparql*')
            ->push($body, $status)
            ->push($body, $status, ['Retry-After' => 'Sun, 29 Nov 2026 12:00:10 GMT'])
            ->push(['head' => ['vars' => ['item']], 'results' => ['bindings' => $bindings]]);

        expect(app(WikidataClient::class)->sparql('SELECT ?item WHERE { ?item wdt:P31 wd:Q5 }'))->toBe($bindings);
        Http::assertSentCount(3);
        // The first wait moved the frozen clock by 1 s, so the HTTP date is 9 s away.
        Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(9)->seconds()]);
    })->with([
        '502' => [502, 'Bad gateway'],
        '504' => [504, 'Gateway timeout'],
    ]);

    it('gives up on a SPARQL gateway error after 5 attempts', function (int $status, string $message) {
        $sequence = Http::fakeSequence('https://query.wikidata.org/sparql*');
        foreach (range(1, 6) as $ignored) {
            $sequence->push('Gateway error', $status);
        }

        expect(fn () => app(WikidataClient::class)->sparql('SELECT ?item WHERE { ?item wdt:P31 wd:Q5 }'))
            ->toThrow(WikidataException::class, "Wikidata request failed after 5 attempts: {$message}");
        Http::assertSentCount(5);
        Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(2)->seconds(), Sleep::for(4)->seconds(), Sleep::for(8)->seconds()]);
    })->with([
        '502' => [502, 'HTTP 502'],
        '504' => [504, 'HTTP 504'],
    ]);

    it('retries a 429 from the SPARQL endpoint', function () {
        $bindings = [['item' => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/Q1']]];
        Http::fakeSequence('https://query.wikidata.org/sparql*')
            ->push('Too many requests', 429, ['Retry-After' => '3'])
            ->push(['results' => ['bindings' => $bindings]]);

        expect(app(WikidataClient::class)->sparql('SELECT ?item WHERE { ?item wdt:P31 wd:Q5 } LIMIT 1'))->toBe($bindings);
        Sleep::assertSequence([Sleep::for(3)->seconds()]);
    });

    it('retries a SPARQL answer cut off by the query timeout and returns the complete one', function () {
        $bindings = [['item' => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/Q1']]];
        Http::fakeSequence('https://query.wikidata.org/sparql*')
            ->push(truncatedSparqlBody())
            ->push(['head' => ['vars' => ['item']], 'results' => ['bindings' => $bindings]]);

        expect(app(WikidataClient::class)->sparql('SELECT ?item WHERE { ?item wdt:P31 wd:Q5 }'))->toBe($bindings);
        Http::assertSentCount(2);
        Sleep::assertSequence([Sleep::for(1)->seconds()]);
    });

    it('retries a connection the server closed before the whole answer arrived', function () {
        // What the 39 s people query got on 2026-11-29 from query.wikidata.org.
        $bindings = [['item' => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/Q1']]];
        $attempts = 0;
        Http::fake(['https://query.wikidata.org/sparql*' => function (Request $request) use (&$attempts, $bindings) {
            if (++$attempts === 1) {
                return Http::failedConnection('cURL error 18: transfer closed with outstanding read data remaining')($request);
            }

            return Http::response(['head' => ['vars' => ['item']], 'results' => ['bindings' => $bindings]]);
        }]);

        expect(app(WikidataClient::class)->sparql('SELECT ?item WHERE { ?item wdt:P31 wd:Q5 }'))->toBe($bindings)
            ->and($attempts)->toBe(2);
        Sleep::assertSequence([Sleep::for(1)->seconds()]);
    });

    it('throws the connection error after 5 attempts', function () {
        Http::fake(['https://www.wikidata.org/w/api.php*' => Http::failedConnection('cURL error 28: Operation timed out')]);

        $e = wikidataFailure(fn () => app(WikidataClient::class)->entities(['Q1']));

        expect($e->getMessage())->toBe('Wikidata request failed after 5 attempts: cURL error 28: Operation timed out')
            ->and($e->getPrevious())->toBeInstanceOf(ConnectionException::class);
        Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(2)->seconds(), Sleep::for(4)->seconds(), Sleep::for(8)->seconds()]);
    });

    it('throws after 5 SPARQL answers that are truncated or have no results.bindings', function (string $body, string $start) {
        $sequence = Http::fakeSequence('https://query.wikidata.org/sparql*');
        foreach (range(1, 6) as $ignored) {
            $sequence->push($body);
        }

        expect(fn () => app(WikidataClient::class)->sparql('SELECT ?item WHERE { ?item wdt:P31 wd:Q5 }'))
            ->toThrow(WikidataException::class, 'Wikidata request failed after 5 attempts: SPARQL answer truncated or invalid: '.$start);
        Http::assertSentCount(5);
        Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(2)->seconds(), Sleep::for(4)->seconds(), Sleep::for(8)->seconds()]);
    })->with([
        'truncated' => [truncatedSparqlBody(), '{"head":{"vars":["item"]},"results":{"bindings":['],
        'no results.bindings' => ['{"head":{"vars":["item"]},"results":{}}', '{"head":{"vars":["item"]},"results":{}}'],
    ]);

    it('does not take a failed SPARQL request for a truncated answer', function () {
        Http::fakeSequence('https://query.wikidata.org/sparql*')->push('Query is malformed', 400);

        $e = wikidataFailure(fn () => app(WikidataClient::class)->sparql('SELECT'));

        expect($e->getPrevious())->toBeInstanceOf(RequestException::class)
            ->and($e->getMessage())->toBe("HTTP request returned status code 400:\nQuery is malformed\n");
        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
    });

    it('gives up after 5 attempts and throws', function (int $status, array $body, string $message) {
        $sequence = Http::fakeSequence('https://www.wikidata.org/w/api.php*');
        foreach (range(1, 6) as $ignored) {
            $sequence->push($body, $status);
        }

        expect(fn () => app(WikidataClient::class)->entities(['Q1']))
            ->toThrow(WikidataException::class, "Wikidata request failed after 5 attempts: {$message}");
        Http::assertSentCount(5);
        Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(2)->seconds(), Sleep::for(4)->seconds(), Sleep::for(8)->seconds()]);
        expect(File::exists($this->cacheDir))->toBeFalse();
    })->with([
        '429' => [429, ['error' => 'busy'], 'HTTP 429'],
        '503' => [503, ['error' => 'busy'], 'HTTP 503'],
        '502' => [502, ['error' => 'bad gateway'], 'HTTP 502'],
        '504' => [504, ['error' => 'gateway timeout'], 'HTTP 504'],
        'maxlag' => [200, maxlagResponse(), 'maxlag'],
    ]);

    it('does not retry other errors', function () {
        Http::fakeSequence('https://www.wikidata.org/w/api.php*')
            ->push('Bad request', 400)
            ->push(q1Response());

        $e = wikidataFailure(fn () => app(WikidataClient::class)->entities(['Q1']));

        expect($e->getPrevious())->toBeInstanceOf(RequestException::class)
            ->and($e->getMessage())->toBe($e->getPrevious()?->getMessage());
        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
    });

    it('paces the requests of every part of the app, which share one client', function () {
        Http::fake(['https://www.wikidata.org/w/api.php*' => fn (Request $request) => Http::response(q1Response((string) $request['ids']))]);

        expect(app(WikidataClient::class))->toBe(app(WikidataClient::class));
        app(WikidataClient::class)->entities(['Q1']);
        app(WikidataClient::class)->entities(['Q2']);

        Sleep::assertSequence([Sleep::for(200)->milliseconds()]);
    });

    it('keeps at least 200 ms between two requests', function () {
        $sentAt = [];
        Http::fake(function (Request $request) use (&$sentAt) {
            $sentAt[] = Carbon::now()->getTimestampMs();

            return str_contains($request->url(), 'sparql') ? Http::response(['results' => ['bindings' => []]]) : Http::response(q1Response((string) $request['ids']));
        });
        $client = app(WikidataClient::class);

        $client->entities(['Q1']);
        $client->entities(['Q1']);
        $this->travel(150)->milliseconds();
        $client->sparql('SELECT ?item WHERE { ?item wdt:P31 wd:Q5 } LIMIT 1');
        $this->travel(300)->milliseconds();
        $client->entities(['Q2']);

        Http::assertSentCount(4);
        Sleep::assertSequence([Sleep::for(200)->milliseconds(), Sleep::for(50)->milliseconds()]);
        expect(array_map(fn (int $a, int $b) => $b - $a, array_slice($sentAt, 0, -1), array_slice($sentAt, 1)))->toBe([200, 200, 300]);
    });
});

it('throws on a wbgetentities error response', function () {
    Http::fake(['https://www.wikidata.org/w/api.php*' => Http::response(['error' => ['code' => 'no-such-entity', 'info' => 'Could not find an entity']])]);

    expect(fn () => app(WikidataClient::class)->entities(['Q1']))->toThrow(WikidataException::class, 'no-such-entity');
});

it('throws a WikidataException that existing RuntimeException handlers (catalogue:fetch) still catch', function () {
    expect(new WikidataException('x'))->toBeInstanceOf(RuntimeException::class);
});

/*
 * A client that records to a RawAnswers (the catalogue fetch): every usable answer is on disk before the caller reads
 * it, and a request that was saved is answered from disk. The entity cache is not used (the run's answers replace it).
 */

const SAVED_QUERY = 'SELECT ?item WHERE { ?item wdt:P31 wd:Q5 } LIMIT 1';

function sparqlAnswer(string $qid = 'Q42'): array
{
    return ['head' => ['vars' => ['item']], 'results' => ['bindings' => [['item' => ['type' => 'uri', 'value' => "http://www.wikidata.org/entity/{$qid}"]]]]];
}

it('saves a SPARQL answer as it arrives and answers the same query from disk the next time', function () {
    Http::fake(['query.wikidata.org/*' => Http::response(sparqlAnswer())]);
    $answers = new RawAnswers(storage_path('framework/testing/raw-answers-'.Str::random(10)));
    $client = app(WikidataClient::class)->forCatalogueFetch()->recordingTo($answers);

    $first = $client->sparql(SAVED_QUERY);
    $again = app(WikidataClient::class)->forCatalogueFetch()->recordingTo($answers)->sparql(SAVED_QUERY);

    expect($first)->toBe(sparqlAnswer()['results']['bindings'])
        ->and($again)->toBe($first)
        ->and($answers->count())->toBe(1)
        ->and(json_decode((string) $answers->get(RawAnswers::key('sparql', SAVED_QUERY)), true))->toBe(sparqlAnswer());
    Http::assertSentCount(1);
    File::deleteDirectory($answers->dir);
});

it('saves every wbgetentities request of a recording client and asks for none of them twice', function () {
    fakeWbgetentities();
    $answers = new RawAnswers(storage_path('framework/testing/raw-answers-'.Str::random(10)));
    $qids = array_map(fn (int $i) => "Q{$i}", range(1, 120));
    $client = app(WikidataClient::class)->forCatalogueFetch()->recordingTo($answers);

    $first = $client->entities($qids, WikidataClient::CATALOGUE_LANGUAGES);
    $second = app(WikidataClient::class)->forCatalogueFetch()->recordingTo($answers)->entities($qids, WikidataClient::CATALOGUE_LANGUAGES);

    expect($second)->toBe($first)
        ->and($answers->count())->toBe(3);
    Http::assertSentCount(3);
    // Neither the entity cache nor its info revalidation: the run's answers stand in for them.
    expect(File::exists($this->cacheDir))->toBeFalse();
    File::deleteDirectory($answers->dir);
});

it('saves an answer that is not usable nowhere, and asks for it again', function (Closure $answer) {
    Http::fake(['*.wikidata.org/*' => Http::sequence()->push($answer(), 200)->push(sparqlAnswer())->push(['entities' => ['Q1' => ['id' => 'Q1', 'lastrevid' => 5, 'labels' => [], 'claims' => []]]])]);
    $answers = new RawAnswers(storage_path('framework/testing/raw-answers-'.Str::random(10)));
    $client = app(WikidataClient::class)->forCatalogueFetch()->recordingTo($answers);

    expect($client->sparql(SAVED_QUERY))->toBe(sparqlAnswer()['results']['bindings'])
        ->and($answers->count())->toBe(1);
    File::deleteDirectory($answers->dir);
})->with([
    'a SPARQL body cut off by a stack trace' => [fn () => 'java.util.concurrent.TimeoutException at com.bigdata'],
    'a SPARQL body without results' => [fn () => ['head' => []]],
]);

it('does not save a wbgetentities error, and a saved file that cannot be read counts as missing', function () {
    $answers = new RawAnswers(storage_path('framework/testing/raw-answers-'.Str::random(10)));
    $client = app(WikidataClient::class)->forCatalogueFetch()->recordingTo($answers);
    Http::fake(['*.wikidata.org/*' => Http::sequence()->push(['error' => ['code' => 'badvalue', 'info' => 'bad']])->push(sparqlAnswer())]);

    expect(fn () => $client->entities(['Q1'], WikidataClient::CATALOGUE_LANGUAGES))->toThrow(WikidataException::class, 'wbgetentities error')
        ->and($answers->count())->toBe(0);

    // A saved answer that is no gzip (a crash before the rename never leaves one, a full disk might) is asked for again.
    File::ensureDirectoryExists("{$answers->dir}/answers");
    File::put("{$answers->dir}/answers/".RawAnswers::key('sparql', SAVED_QUERY).'.json.gz', 'not gzip');

    expect($client->sparql(SAVED_QUERY))->toBe(sparqlAnswer()['results']['bindings'])
        ->and($answers->get(RawAnswers::key('sparql', SAVED_QUERY)))->toBeString();
    File::deleteDirectory($answers->dir);
});

it('fetches a chunk again when its saved wbgetentities answer answers none of its ids', function (string $saved) {
    fakeWbgetentities();
    $answers = new RawAnswers(storage_path('framework/testing/raw-answers-'.Str::random(10)));
    $answers->put(RawAnswers::key('entities', 'Q1|Q2', WikidataClient::CATALOGUE_PROPS, WikidataClient::CATALOGUE_LANGUAGES), $saved);
    $client = app(WikidataClient::class)->forCatalogueFetch()->recordingTo($answers);

    expect(array_keys($client->entities(['Q1', 'Q2'], WikidataClient::CATALOGUE_LANGUAGES)))->toBe(['Q1', 'Q2']);
    Http::assertSentCount(1);
    // The new answer replaced the unusable one: a resume asks for nothing.
    expect(array_keys(app(WikidataClient::class)->forCatalogueFetch()->recordingTo($answers)->entities(['Q1', 'Q2'], WikidataClient::CATALOGUE_LANGUAGES)))->toBe(['Q1', 'Q2']);
    Http::assertSentCount(1);
    File::deleteDirectory($answers->dir);
})->with([
    'no entities' => ['{"entities":[],"success":1}'],
    'an empty entities object' => ['{"entities":{},"success":1}'],
    'entities that are none of the ids' => ['{"entities":{"Q99":{"id":"Q99","lastrevid":1}},"success":1}'],
]);

it('keeps the entity cache for a client that records nothing', function () {
    fakeWbgetentities();

    app(WikidataClient::class)->entities(['Q1']);

    expect(File::exists("{$this->cacheDir}/Q1-1001.json"))->toBeTrue();
});

it('names an answer by its request, so the same request finds the same file', function () {
    expect(RawAnswers::key('sparql', 'a'))->toBe(RawAnswers::key('sparql', 'a'))
        ->not->toBe(RawAnswers::key('sparql', 'b'))
        ->not->toBe(RawAnswers::key('entities', 'a'))
        ->and(RawAnswers::key('entities', 'Q1|Q2', 'props', 'en'))->not->toBe(RawAnswers::key('entities', 'Q1|Q2', 'props', 'en|mul'))
        ->and(RawAnswers::key('entities', 'ab', 'c'))->not->toBe(RawAnswers::key('entities', 'a', 'bc'));
});

it('writes an answer under a temporary name and renames it, leaving no temporary file', function () {
    $answers = new RawAnswers(storage_path('framework/testing/raw-answers-'.Str::random(10)));

    $answers->put('sparql-x', '{"a":1}');

    expect($answers->get('sparql-x'))->toBe('{"a":1}')
        ->and($answers->get('sparql-y'))->toBeNull()
        ->and(array_map('basename', File::files("{$answers->dir}/answers")))->toBe(['sparql-x.json.gz']);
    File::deleteDirectory($answers->dir);
});
