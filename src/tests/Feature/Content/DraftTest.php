<?php

use App\Content\Drafting\Datasets;
use App\Content\Wikidata\WikidataClient;
use App\Support\TextNormalizer;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/*
 * content:draft-people, content:draft-winners and content:draft-results against faked Wikidata and GitHub responses.
 * The fixtures in tests/Fixtures/content/drafting/ copy real rows (Fjelstul, martj42, openfootball at the pinned
 * commits; World Cup edition QIDs and labels from Wikidata) except where a disagreement is needed:
 * martj42 results.csv has the 2018 final as 4-1 (real 4-2) and England v Iran 2022 as 6-1 (real 6-2), the 1986
 * edition names Brazil as winner (real Argentina), the Fjelstul matches.csv has no Senegal v Netherlands row, and
 * the people are fictional.
 */

const DRAFTING_FIXTURES = __DIR__.'/../../Fixtures/content/drafting';

const LIVE_PACK_FILES = ['entities.json', 'quickfire.json', 'connections.json', 'step_by_step.json', 'associations.json', 'words.json', 'scopes.json'];

const GITHUB_PERMALINK = '#^https://github\.com/[\w.-]+/[\w.-]+/blob/[0-9a-f]{40}/\S+$#';

beforeEach(function () {
    $this->pack = storage_path('framework/testing/content-pack-'.Str::random(10));
    $this->cacheDir = storage_path('framework/testing/content-cache-'.Str::random(10));
    File::ensureDirectoryExists("{$this->pack}/drafts");
    File::put("{$this->pack}/drafts/.gitkeep", '');
    foreach (LIVE_PACK_FILES as $file) {
        File::put("{$this->pack}/{$file}", "[]\n");
    }
    config([
        'content.path' => $this->pack,
        'content.drafts_path' => "{$this->pack}/drafts",
        'content.cache_path' => $this->cacheDir,
        'content.contact_email' => 'content@example.org',
    ]);
    $this->before = draftingSnapshot($this->pack);
    $this->liveBefore = liveContentHashes();
    Http::preventStrayRequests();
    Sleep::fake();
});

afterEach(function () {
    File::deleteDirectory($this->pack);
    File::deleteDirectory($this->cacheDir);
});

/** @return array<string, string> sha1 of every file under $dir, keyed by its relative path */
function draftingSnapshot(string $dir): array
{
    $hashes = [];
    foreach (File::allFiles($dir, true) as $file) {
        $hashes[str_replace('\\', '/', $file->getRelativePathname())] = sha1_file($file->getPathname());
    }
    ksort($hashes);

    return $hashes;
}

/** @return array<string, string|null> sha1 of the seven live pack files in src/database/content (null when absent) */
function liveContentHashes(): array
{
    $hashes = [];
    foreach (LIVE_PACK_FILES as $file) {
        $path = database_path("content/{$file}");
        $hashes[$file] = File::exists($path) ? sha1_file($path) : null;
    }

    return $hashes;
}

/** The files a command added or changed under the test pack; asserts the live pack is untouched. */
function draftingChanges(): array
{
    expect(liveContentHashes())->toBe(test()->liveBefore);
    $after = draftingSnapshot(test()->pack);

    return array_keys(array_diff_assoc($after, test()->before));
}

function draftFile(string $name): array
{
    return json_decode(File::get(test()->pack."/drafts/{$name}"), true, flags: JSON_THROW_ON_ERROR);
}

function draftingFixture(string $path): string
{
    return File::get(DRAFTING_FIXTURES."/{$path}");
}

/**
 * Fakes Wikidata (the given SPARQL result, entities from the given fixture, generated players for unknown ids)
 * and the raw.githubusercontent.com files of the datasets. $replace serves other text for a dataset file, keyed by
 * its repository path (e.g. jfjelstul/worldcup/data-csv/matches.csv).
 *
 * @param  array<string, string>  $replace
 */
function fakeDraftingServices(?string $sparqlFixture = null, ?string $entitiesFixture = null, array $extraQids = [], array $replace = []): void
{
    $sparql = $sparqlFixture === null ? ['results' => ['bindings' => []]] : json_decode(draftingFixture($sparqlFixture), true);
    foreach ($extraQids as $qid) {
        $sparql['results']['bindings'][] = ['item' => ['type' => 'uri', 'value' => "http://www.wikidata.org/entity/{$qid}"]];
    }
    $known = $entitiesFixture === null ? [] : json_decode(draftingFixture($entitiesFixture), true);
    $files = [
        'jfjelstul/worldcup/data-csv/tournaments.csv' => 'fjelstul/tournaments.csv',
        'jfjelstul/worldcup/data-csv/matches.csv' => 'fjelstul/matches.csv',
        'martj42/international_results/results.csv' => 'martj42/results.csv',
        'openfootball/worldcup.json/2022/worldcup.json' => 'openfootball/worldcup-2022.json',
    ];

    Http::fake(function (Request $request) use ($sparql, $known, $files, $replace) {
        $url = $request->url();
        if (str_starts_with($url, 'https://www.wikidata.org/w/api.php?')) {
            $entities = [];
            foreach (explode('|', (string) $request['ids']) as $qid) {
                $entities[$qid] = $known[$qid] ?? [
                    'type' => 'item', 'id' => $qid, 'lastrevid' => 3000000000 + (int) mb_substr($qid, 1),
                    'labels' => ['en' => ['language' => 'en', 'value' => "Generated {$qid}"]], 'claims' => [], 'sitelinks' => [],
                ];
            }

            return Http::response(['entities' => $entities, 'success' => 1]);
        }
        if (str_starts_with($url, 'https://query.wikidata.org/sparql?')) {
            return Http::response($sparql);
        }
        if (preg_match('#^https://raw\.githubusercontent\.com/([\w.-]+/[\w.-]+)/([0-9a-f]{40})/(.+)$#', $url, $m) === 1
            && isset($files["{$m[1]}/{$m[3]}"])) {
            return Http::response($replace["{$m[1]}/{$m[3]}"] ?? draftingFixture($files["{$m[1]}/{$m[3]}"]));
        }

        return null;
    });
}

/** @return list<Request> */
function wikidataRequests(): array
{
    return collect(Http::recorded())->map(fn (array $pair) => $pair[0])
        ->filter(fn (Request $r) => str_contains($r->url(), 'wikidata.org'))->values()->all();
}

/** Asserts a Quickfire draft item is in pack format: 4 options, the answer matching exactly one. */
function expectQuickfireItem(array $item): void
{
    expect($item)->toHaveKeys(['key', 'question', 'options', 'answer', 'facts_as_of', 'sources'])
        ->and($item['key'])->toMatch('/^[a-z0-9]+(-[a-z0-9]+)*$/')
        ->and($item['options'])->toHaveCount(4)
        ->and(collect($item['options'])->filter(fn (string $o) => TextNormalizer::norm($o) === TextNormalizer::norm($item['answer'])))->toHaveCount(1)
        ->and(count($item['sources']))->toBeGreaterThanOrEqual(2);
}

it('drafts people from Wikidata into drafts/ only, with revision permalinks and dated facts', function () {
    $this->travelTo('2026-11-28 12:00:00');
    fakeDraftingServices('wikidata/people-sparql.json', 'wikidata/people-entities.json');

    $this->artisan('content:draft-people', ['--min-sitelinks' => 40])
        ->expectsOutputToContain('Skipped Q900003: no English label')
        ->assertSuccessful();

    expect(draftingChanges())->toBe(['drafts/people-2026-11-28.json']);
    $draft = draftFile('people-2026-11-28.json');
    expect(array_column($draft, 'qid'))->toBe(['Q900001', 'Q900002']);

    [$alex, $bea] = $draft;
    expect($alex)->toMatchArray(['qid' => 'Q900001', 'kind' => 'person', 'name' => 'Alex Example', 'aliases' => []])
        ->and($alex['sources'])->toBe([[
            'url' => 'https://www.wikidata.org/w/index.php?title=Q900001&oldid=2400000001',
            'note' => 'Wikidata Q900001, revision 2400000001',
        ]])
        ->and($alex['facts'])->toBe([
            'sitelinks' => 42,
            'date_of_birth' => [['date' => '1987-06-24', 'precision' => 11]],
            'citizenship' => [['qid' => 'Q900101', 'label' => 'Examplia']],
            'positions' => [['qid' => 'Q900201', 'label' => 'forward']],
            'teams' => [[
                'qid' => 'Q900301', 'label' => 'Example United',
                'start' => ['date' => '2004', 'precision' => 9],
                'end' => ['date' => '2021-08-10', 'precision' => 11],
            ]],
        ])
        ->and($bea['sources'][0]['url'])->toBe('https://www.wikidata.org/w/index.php?title=Q900002&oldid=2400000002')
        ->and($bea['facts']['date_of_birth'])->toBe([['date' => '1990-05', 'precision' => 10]])
        ->and($bea['facts']['citizenship'])->toBe([['qid' => 'Q900101', 'label' => 'Examplia']]);

    // Deprecated-rank statements (a 1988 birth date, Deprecated FC) and unlisted qualifiers are not drafted.
    $json = File::get("{$this->pack}/drafts/people-2026-11-28.json");
    expect($json)->not->toContain('1988')
        ->not->toContain('Q900302')
        ->not->toContain('Deprecated FC')
        ->not->toContain('qualifier-not-kept');

    // The SPARQL query selects QIDs only, with the sitelink threshold.
    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://query.wikidata.org/sparql')
        && str_contains((string) $r['query'], 'SELECT ?item WHERE')
        && str_contains((string) $r['query'], 'wd:Q937857')
        && str_contains((string) $r['query'], '?sitelinks >= 40'));
});

it('asks Wikidata for at most 50 ids per request and sends the User-Agent on every request', function () {
    $this->travelTo('2026-11-28 12:00:00');
    $extra = array_map(fn (int $i) => 'Q'.(910000 + $i), range(1, 57));
    fakeDraftingServices('wikidata/people-sparql.json', 'wikidata/people-entities.json', $extra);

    $this->artisan('content:draft-people')->assertSuccessful();

    $requested = [];
    $sizes = [];
    foreach (wikidataRequests() as $request) {
        expect($request->header('User-Agent'))->toBe(['FootyKnowledge/1.0 (content@example.org)']);
        if (str_contains($request->url(), 'wbgetentities')) {
            $ids = explode('|', (string) $request['ids']);
            $sizes[] = count($ids);
            $requested = [...$requested, ...$ids];
        }
    }
    expect(max($sizes))->toBe(50)
        ->and(collect($sizes)->every(fn (int $n) => $n <= 50))->toBeTrue()
        ->and(array_diff(['Q900001', 'Q900002', 'Q900003', ...$extra], $requested))->toBe([])
        ->and(draftFile('people-2026-11-28.json'))->toHaveCount(59);
    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://query.wikidata.org/sparql')
        && str_contains((string) $r['query'], '?sitelinks >= 40'));
});

it('runs with the repo URL as the User-Agent contact when the contact e-mail is empty', function (string $command, array $arguments, string $draft) {
    $this->travelTo('2026-11-28 12:00:00');
    fakeDraftingServices(...($command === 'content:draft-people'
        ? ['wikidata/people-sparql.json', 'wikidata/people-entities.json']
        : ['wikidata/editions-sparql.json', 'wikidata/editions-entities.json']));
    config(['content.contact_email' => '']);

    $this->artisan($command, $arguments)->assertSuccessful();

    expect(draftingChanges())->toBe([$draft])
        ->and(wikidataRequests())->not->toBeEmpty();
    foreach (wikidataRequests() as $request) {
        expect($request->header('User-Agent'))->toBe(['FootyKnowledge/1.0 (https://github.com/abekarovski/footy-knowledge)']);
    }
})->with([
    'people' => ['content:draft-people', [], 'drafts/people-2026-11-28.json'],
    'winners' => ['content:draft-winners', ['competition' => 'Q19317'], 'drafts/winners-Q19317.json'],
]);

it('drafts World Cup winners cross-checked against Fjelstul and martj42, leaving out every disagreement', function () {
    fakeDraftingServices('wikidata/editions-sparql.json', 'wikidata/editions-entities.json');

    $this->artisan('content:draft-winners', ['competition' => 'Q19317'])
        ->expectsOutputToContain('Disagreement: 1986 FIFA World Cup (Q46938): Wikidata winner Brazil, Fjelstul tournaments.csv winner Argentina')
        ->expectsOutputToContain('Disagreement: 2018 FIFA World Cup (Q170645): final France v Croatia 4-2 in Fjelstul matches.csv, martj42 results.csv has 4-1')
        ->expectsOutputToContain('Disagreement: 2026 FIFA World Cup (Q5020214): no 2026 row in Fjelstul tournaments.csv')
        ->expectsOutputToContain('3 drafted, 3 disagreements')
        ->assertSuccessful();

    expect(draftingChanges())->toBe(['drafts/winners-Q19317.json']);
    $draft = collect(draftFile('winners-Q19317.json'))->keyBy('key');
    expect($draft->keys()->all())->toBe(['1950-fifa-world-cup-winner', '1974-fifa-world-cup-winner', '2022-fifa-world-cup-winner']);
    $draft->each(fn (array $item) => expectQuickfireItem($item));

    $final2022 = $draft['2022-fifa-world-cup-winner'];
    expect($final2022['question'])->toBe('Who won the 2022 FIFA World Cup?')
        ->and($final2022['answer'])->toBe('Argentina')
        ->and($final2022['options'])->toContain('France')
        ->and($final2022['facts_as_of'])->toBeNull()
        // The deprecated France winner statement is ignored; the source is the revision the draft was built from.
        ->and($final2022['sources'][0])->toBe([
            'url' => 'https://www.wikidata.org/w/index.php?title=Q284163&oldid=2547887431',
            'note' => 'Wikidata Q284163, revision 2547887431: winner (P1346)',
        ]);
    expect($draft['1974-fifa-world-cup-winner']['answer'])->toBe('West Germany')
        ->and($draft['1950-fifa-world-cup-winner']['answer'])->toBe('Uruguay');

    foreach ($draft as $item) {
        expect($item['sources'][0]['url'])->toMatch('#^https://www\.wikidata\.org/w/index\.php\?title=Q[1-9]\d*&oldid=\d+$#');
        foreach (array_slice($item['sources'], 1) as $source) {
            expect($source['url'])->toMatch(GITHUB_PERMALINK);
        }
    }
    $fjelstul = collect($final2022['sources'])->firstWhere('url', 'https://github.com/jfjelstul/worldcup/blob/35a8667f518b07469182ae16d35574dd0e7a00fb/data-csv/tournaments.csv');
    expect($fjelstul['note'])->toContain('CC-BY-SA 4.0')->toContain('Joshua C. Fjelstul');
    expect(collect($final2022['sources'])->pluck('url'))
        ->toContain('https://github.com/martj42/international_results/blob/ca84241bb3eed854a1956a2fab442fe4daad40dd/results.csv');

    $json = File::get("{$this->pack}/drafts/winners-Q19317.json");
    expect($json)->not->toContain('1986 FIFA World Cup')->not->toContain('2018 FIFA World Cup')->not->toContain('2026 FIFA World Cup');
    expect(collect(wikidataRequests())->every(fn (Request $r) => $r->header('User-Agent') === ['FootyKnowledge/1.0 (content@example.org)']))->toBeTrue();
});

it('cites the final only for an edition whose tournaments.csv row has a final', function () {
    // A 1950 deciding match with stage_name final, constructed for this test: tournaments.csv has final 0 for 1950
    // and martj42 results.csv has no row for it. The winners draft cites no final for 1950 and still cites both
    // finals of 1974 and 2022.
    $matches = draftingFixture('fjelstul/matches.csv')
        ."9999,WC-1950,1950 FIFA Men's World Cup,M-1950-22,Uruguay vs Brazil,final,not applicable,0,1,0,0,1950-07-16,15:00,S-999,Test Stadium,Rio de Janeiro,Brazil,T-85,Uruguay,URY,T-12,Brazil,BRA,2–1,2,1,1,-1,0,0,0-0,0,0,home team win,1,0,0\n";
    expect(str_getcsv(explode("\n", draftingFixture('fjelstul/tournaments.csv'))[1])[17])->toBe('0');
    fakeDraftingServices('wikidata/editions-sparql.json', 'wikidata/editions-entities.json', replace: [
        'jfjelstul/worldcup/data-csv/matches.csv' => $matches,
    ]);

    $this->artisan('content:draft-winners', ['competition' => 'Q19317'])
        ->expectsOutputToContain('3 drafted, 3 disagreements')
        ->assertSuccessful();

    $draft = collect(draftFile('winners-Q19317.json'))->keyBy('key');
    $sources = fn (string $key) => collect($draft[$key]['sources'])->pluck('url')->all();
    $tournaments = 'https://github.com/jfjelstul/worldcup/blob/35a8667f518b07469182ae16d35574dd0e7a00fb/data-csv/tournaments.csv';
    $fjelstulMatches = 'https://github.com/jfjelstul/worldcup/blob/35a8667f518b07469182ae16d35574dd0e7a00fb/data-csv/matches.csv';
    $results = 'https://github.com/martj42/international_results/blob/ca84241bb3eed854a1956a2fab442fe4daad40dd/results.csv';
    expect($draft['1950-fifa-world-cup-winner']['answer'])->toBe('Uruguay')
        ->and($sources('1950-fifa-world-cup-winner'))->toBe(['https://www.wikidata.org/w/index.php?title=Q132515&oldid=2500000005', $tournaments])
        ->and(array_slice($sources('1974-fifa-world-cup-winner'), 1))->toBe([$tournaments, $fjelstulMatches, $results])
        ->and(array_slice($sources('2022-fifa-world-cup-winner'), 1))->toBe([$tournaments, $fjelstulMatches, $results]);
});

it('refuses a competition it has no dataset for, before any request', function (string $competition, string $message) {
    Http::fake();

    $this->artisan('content:draft-winners', ['competition' => $competition])
        ->expectsOutputToContain($message)
        ->assertFailed();

    Http::assertNothingSent();
    expect(draftingChanges())->toBe([]);
})->with([
    'unsupported QID' => ['Q18756', 'No dataset to cross-check Q18756 against. Supported: Q19317'],
    'not a QID' => ['world-cup', '"world-cup" is not a QID'],
]);

it('prints one line, drafts nothing and fails when Wikidata fails after the retries', function (string $command, array $arguments, Closure $fake, string $message) {
    Http::fake($fake());

    $exit = Artisan::call($command, $arguments);

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toBe("Nothing drafted: {$message}\n")
        ->and(draftingChanges())->toBe([]);
})->with([
    'people' => ['content:draft-people', []],
    'winners' => ['content:draft-winners', ['competition' => 'Q19317']],
])->with([
    'HTTP 500' => [
        fn () => fn () => Http::response('Internal Server Error', 500),
        'HTTP request returned status code 500: Internal Server Error',
    ],
    'failed connection' => [
        fn () => Http::failedConnection('cURL error 7: Failed to connect to query.wikidata.org port 443'),
        'Wikidata request failed after 5 attempts: cURL error 7: Failed to connect to query.wikidata.org port 443',
    ],
    // The SPARQL query answers one item, the wbgetentities request for it an error.
    'wbgetentities error' => [
        fn () => fn (Request $request) => str_starts_with($request->url(), 'https://query.wikidata.org/sparql?')
            ? Http::response(['results' => ['bindings' => [
                ['item' => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/Q900001'], 'edition' => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/Q900001']],
            ]]])
            : Http::response(['error' => ['code' => 'internal_api_error_DBConnectionError', 'info' => 'Cannot access the database']]),
        'Wikidata wbgetentities error: {"code":"internal_api_error_DBConnectionError","info":"Cannot access the database"}',
    ],
]);

it('lets an error that is not a Wikidata or download failure through with its stack trace, drafting nothing', function (string $command, array $arguments) {
    Http::fake();
    // A bug in the drafter or anything below it, not an answer of Wikidata.
    app()->instance(WikidataClient::class, new class extends WikidataClient
    {
        public function sparql(string $query): array
        {
            throw new RuntimeException('A bug, not a Wikidata failure');
        }
    });

    expect(fn () => Artisan::call($command, $arguments))->toThrow(RuntimeException::class, 'A bug, not a Wikidata failure')
        ->and(draftingChanges())->toBe([]);
    Http::assertNothingSent();
})->with([
    'people' => ['content:draft-people', []],
    'winners' => ['content:draft-winners', ['competition' => 'Q19317']],
]);

it('content:draft-winners prints one line naming the dataset file, drafts nothing and fails when a dataset download fails', function (Closure $github, string $message) {
    // Registered before the other fakes, so it answers every raw.githubusercontent.com request.
    Http::fake(['https://raw.githubusercontent.com/*' => $github()]);
    fakeDraftingServices('wikidata/editions-sparql.json', 'wikidata/editions-entities.json');

    $exit = Artisan::call('content:draft-winners', ['competition' => 'Q19317']);

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toBe('Nothing drafted: Could not download '.Datasets::rawUrl(Datasets::FJELSTUL, Datasets::FJELSTUL_TOURNAMENTS).": {$message}\n")
        ->and(draftingChanges())->toBe([]);
})->with([
    'HTTP 404' => [fn () => Http::response('404: Not Found', 404), 'HTTP request returned status code 404: 404: Not Found'],
    'failed connection' => [
        fn () => Http::failedConnection('cURL error 7: Failed to connect to raw.githubusercontent.com port 443'),
        'cURL error 7: Failed to connect to raw.githubusercontent.com port 443',
    ],
]);

it('drafts Fjelstul World Cup results cross-checked against martj42', function () {
    fakeDraftingServices();

    $this->artisan('content:draft-results', ['source' => 'fjelstul', 'season' => '2022'])
        ->expectsOutputToContain('Disagreement: England v Iran (2022-11-21): 6-2 in Fjelstul matches.csv, martj42 results.csv has 6-1')
        ->expectsOutputToContain('3 drafted, 1 disagreement')
        ->assertSuccessful();

    expect(draftingChanges())->toBe(['drafts/results-fjelstul-2022.json']);
    $draft = collect(draftFile('results-fjelstul-2022.json'))->keyBy('key');
    expect($draft->keys()->all())->toBe([
        'world-cup-2022-qatar-ecuador-2022-11-20',
        'world-cup-2022-england-united-states-2022-11-25',
        'world-cup-2022-argentina-france-2022-12-18',
    ]);
    $draft->each(fn (array $item) => expectQuickfireItem($item));

    $final = $draft['world-cup-2022-argentina-france-2022-12-18'];
    expect($final['answer'])->toBe('3-3')
        ->and($final['question'])->toBe('What was the score of Argentina v France at the 2022 FIFA World Cup (final, 2022-12-18), after extra time?')
        ->and(collect($final['sources'])->pluck('url')->all())->toBe([
            'https://github.com/jfjelstul/worldcup/blob/35a8667f518b07469182ae16d35574dd0e7a00fb/data-csv/matches.csv',
            'https://github.com/martj42/international_results/blob/ca84241bb3eed854a1956a2fab442fe4daad40dd/results.csv',
        ]);
    expect($draft['world-cup-2022-qatar-ecuador-2022-11-20']['answer'])->toBe('0-2');
    foreach ($draft as $item) {
        foreach ($item['sources'] as $source) {
            expect($source['url'])->toMatch(GITHUB_PERMALINK);
        }
    }
    expect(File::get("{$this->pack}/drafts/results-fjelstul-2022.json"))->not->toContain('Iran');
    expect(wikidataRequests())->toBe([]);
});

it('drafts openfootball World Cup results cross-checked against Fjelstul', function () {
    fakeDraftingServices();

    $this->artisan('content:draft-results', ['source' => 'worldcup', 'season' => '2022'])
        ->expectsOutputToContain('Disagreement: Senegal v Netherlands (2022-11-21): no match on that date in Fjelstul matches.csv')
        ->expectsOutputToContain('4 drafted, 1 disagreement')
        ->assertSuccessful();

    expect(draftingChanges())->toBe(['drafts/results-worldcup-2022.json']);
    $draft = collect(draftFile('results-worldcup-2022.json'))->keyBy('key');
    expect($draft->keys()->all())->toBe([
        'world-cup-2022-qatar-ecuador-2022-11-20',
        'world-cup-2022-england-iran-2022-11-21',
        'world-cup-2022-england-usa-2022-11-25',
        'world-cup-2022-argentina-france-2022-12-18',
    ]);
    $draft->each(fn (array $item) => expectQuickfireItem($item));
    expect($draft['world-cup-2022-argentina-france-2022-12-18']['answer'])->toBe('3-3')
        ->and($draft['world-cup-2022-england-usa-2022-11-25']['answer'])->toBe('0-0')
        ->and(collect($draft['world-cup-2022-england-iran-2022-11-21']['sources'])->pluck('url')->all())->toBe([
            'https://github.com/openfootball/worldcup.json/blob/516d3825c3bd23fdc298c4014e84bde78f2d4965/2022/worldcup.json',
            'https://github.com/jfjelstul/worldcup/blob/35a8667f518b07469182ae16d35574dd0e7a00fb/data-csv/matches.csv',
        ]);
    expect(File::get("{$this->pack}/drafts/results-worldcup-2022.json"))->not->toContain('Senegal');
});

it('refuses an unknown result source or season, before any request', function (string $source, string $season, string $message) {
    Http::fake();

    $this->artisan('content:draft-results', ['source' => $source, 'season' => $season])
        ->expectsOutputToContain($message)
        ->assertFailed();

    Http::assertNothingSent();
    expect(draftingChanges())->toBe([]);
})->with([
    'unknown source' => ['premierleague', '2022', 'Unknown source "premierleague". Supported: fjelstul, worldcup'],
    'no tournament that year' => ['fjelstul', '2021', 'Unsupported season "2021" for fjelstul'],
    'not in the datasets yet' => ['worldcup', '2026', 'Unsupported season "2026" for worldcup'],
]);
