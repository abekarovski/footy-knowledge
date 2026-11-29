<?php

use App\Catalogue\CatalogueSnapshot;
use App\Catalogue\Fetch\CatalogueFetcher;
use App\Catalogue\Fetch\SnapshotWriter;
use App\Content\Drafting\WikidataItems;
use App\Content\Wikidata\WikidataClient;
use App\Enums\Confederation;
use App\Support\TextNormalizer;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * catalogue:fetch against the recorded Wikidata answers in tests/Fixtures/catalogue/wikidata (what they hold and when
 * they were recorded: its README.md). The fake answers every wbgetentities id from entities.json, every people
 * query with the rows of sparql-people.json inside its sitelink range and every national-team lookup query with the
 * rows of sparql-national-teams.json for the nations it asks for; an id it has no recording for is answered as
 * missing and listed in $this->unrecorded, which every run expects to stay empty.
 */

const FETCH_FIXTURES = __DIR__.'/../../Fixtures/catalogue/wikidata';

const SNAPSHOT_FILES = ['nations', 'stadiums', 'clubs', 'people'];

const SNAPSHOT_KEYS = [
    'nations' => ['qid', 'name', 'fifa_code', 'confederation'],
    'stadiums' => ['qid', 'name', 'nation', 'city', 'capacity', 'opened_year'],
    'clubs' => ['qid', 'name', 'nation', 'city', 'founded_year', 'stadiums'],
    'people' => ['qid', 'name', 'born', 'nation', 'position', 'spells'],
];

beforeEach(function () {
    $this->out = storage_path('framework/testing/catalogue-fetch-'.Str::random(10));
    $this->cacheDir = storage_path('framework/testing/catalogue-fetch-cache-'.Str::random(10));
    $this->packDir = storage_path('framework/testing/catalogue-fetch-pack-'.Str::random(10));
    $this->unrecorded = new ArrayObject;
    config([
        'content.path' => FETCH_FIXTURES.'/pack',
        'content.cache_path' => $this->cacheDir,
        'content.contact_email' => '',
    ]);
});

afterEach(function () {
    File::deleteDirectory($this->out);
    File::deleteDirectory($this->cacheDir);
    File::deleteDirectory($this->packDir);
});

/** @return array<string, array<string, mixed>> */
function fetchFixtureEntities(): array
{
    static $entities = null;

    return $entities ??= json_decode(File::get(FETCH_FIXTURES.'/entities.json'), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Fakes Wikidata with the recordings. $changes maps a QID to a callback that gets the recorded entity ([] for a QID
 * without a recording) and all recorded entities, and returns the one to answer with.
 *
 * @param  array<string, callable(array<string, mixed>, array<string, array<string, mixed>>): array<string, mixed>>  $changes
 * @param  list<array<string, mixed>>|null  $sparqlRows  rows to answer every people query with instead
 */
function fakeCatalogueWikidata(array $changes = [], ?array $sparqlRows = null): void
{
    $entities = fetchFixtureEntities();
    $recordedEntities = $entities;
    foreach ($changes as $qid => $change) {
        $entities[$qid] = $change($entities[$qid] ?? [], $recordedEntities);
    }
    $recorded = json_decode(File::get(FETCH_FIXTURES.'/sparql-people.json'), true, flags: JSON_THROW_ON_ERROR);
    $nationalTeams = json_decode(File::get(FETCH_FIXTURES.'/sparql-national-teams.json'), true, flags: JSON_THROW_ON_ERROR);
    $unrecorded = test()->unrecorded;

    Http::fake(function (Request $request) use ($entities, $recorded, $nationalTeams, $sparqlRows, $unrecorded) {
        $url = $request->url();
        if (str_starts_with($url, 'https://www.wikidata.org/w/api.php?') && $request['action'] === 'wbgetentities') {
            $answer = [];
            foreach (explode('|', (string) $request['ids']) as $qid) {
                if (isset($entities[$qid])) {
                    $answer[$qid] = $entities[$qid];
                } else {
                    $unrecorded[] = $qid;
                    $answer[$qid] = ['id' => $qid, 'missing' => ''];
                }
            }

            return Http::response(['entities' => $answer, 'success' => 1]);
        }
        if (str_starts_with($url, 'https://query.wikidata.org/sparql?') && str_contains((string) $request['query'], 'VALUES ?nation')) {
            preg_match('/VALUES \?nation \{([^}]*)\}/', (string) $request['query'], $values);
            $asked = array_fill_keys(array_map(fn (string $v) => 'http://www.wikidata.org/entity/'.mb_substr($v, 3), preg_split('/\s+/', mb_trim($values[1]))), true);

            return Http::response(['head' => ['vars' => ['nation', 'team']], 'results' => ['bindings' => array_values(array_filter(
                $nationalTeams['results']['bindings'],
                fn (array $row) => isset($asked[$row['nation']['value']]),
            ))]]);
        }
        if (str_starts_with($url, 'https://query.wikidata.org/sparql?')) {
            $query = (string) $request['query'];
            preg_match('/\?sitelinks >= (\d+)/', $query, $from);
            preg_match('/\?sitelinks < (\d+)/', $query, $to);
            $rows = $sparqlRows ?? array_values(array_filter(
                $recorded['results']['bindings'],
                fn (array $row) => (int) $row['sitelinks']['value'] >= (int) ($from[1] ?? PHP_INT_MAX)
                    && (! isset($to[1]) || (int) $row['sitelinks']['value'] < (int) $to[1]),
            ));

            return Http::response(['head' => ['vars' => ['item']], 'results' => ['bindings' => $rows]]);
        }

        return null;
    });
}

/** @return list<Request> */
function catalogueFetchRequests(): array
{
    return collect(Http::recorded())->map(fn (array $pair) => $pair[0])->values()->all();
}

/** @return array<string, array<string, mixed>> the lines of one snapshot file, keyed by QID */
function fetchedRows(string $kind): array
{
    $rows = [];
    foreach (File::lines(test()->out."/{$kind}.jsonl") as $line) {
        if ($line !== '') {
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $rows[$row['qid']] = $row;
        }
    }

    return $rows;
}

/** @return array<string, mixed> */
function fetchedRow(string $kind, string $qid): array
{
    return fetchedRows($kind)[$qid] ?? throw new RuntimeException("{$qid} is not in {$kind}.jsonl");
}

/** @return array<string, string> the snapshot files' contents by name */
function fetchedFiles(string $dir): array
{
    return collect(File::files($dir, true))->mapWithKeys(fn (SplFileInfo $f) => [$f->getFilename() => File::get($f->getPathname())])
        ->sortKeys()->all();
}

/** Runs catalogue:fetch, expects it to succeed with every request recorded, and returns its output. */
function runCatalogueFetch(array $options = []): string
{
    $status = Artisan::call('catalogue:fetch', ['--path' => test()->out, ...$options]);
    $output = Artisan::output();
    expect($status)->toBe(0, $output)
        ->and(test()->unrecorded->getArrayCopy())->toBe([]);

    return $output;
}

it('writes four sorted JSON Lines files with every key in the fixed order', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    expect(array_keys(fetchedFiles($this->out)))->toBe(['clubs.jsonl', 'nations.jsonl', 'people.jsonl', 'stadiums.jsonl']);
    $seen = [];
    foreach (SNAPSHOT_FILES as $kind) {
        $content = File::get("{$this->out}/{$kind}.jsonl");
        expect($content)->not->toBe('')->toEndWith("\n");
        $numbers = [];
        foreach (explode("\n", mb_rtrim($content, "\n")) as $line) {
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            expect(array_keys($row))->toBe(SNAPSHOT_KEYS[$kind])
                ->and($line)->toBe(json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                ->and($row['name'])->toBeString()->not->toBe('')
                ->and(mb_strlen($row['name']))->toBeLessThanOrEqual(150)
                ->and($seen)->not->toHaveKey($row['qid']);
            $seen[$row['qid']] = $kind;
            $numbers[] = (int) mb_substr($row['qid'], 1);
        }
        $sorted = $numbers;
        sort($sorted);
        expect($numbers)->toBe($sorted);
    }

    // Every reference points at a QID of the matching file.
    $nations = fetchedRows('nations');
    $stadiums = fetchedRows('stadiums');
    $clubs = fetchedRows('clubs');
    foreach ($stadiums as $stadium) {
        expect($stadium['nation'] === null || isset($nations[$stadium['nation']]))->toBeTrue();
    }
    foreach ($clubs as $club) {
        expect($club['nation'] === null || isset($nations[$club['nation']]))->toBeTrue();
        foreach ($club['stadiums'] as $home) {
            expect(array_keys($home))->toBe(['stadium', 'from_year', 'to_year'])
                ->and($stadiums)->toHaveKey($home['stadium']);
        }
    }
    foreach (fetchedRows('people') as $person) {
        expect($person['nation'] === null || isset($nations[$person['nation']]))->toBeTrue();
        foreach ($person['spells'] as $spell) {
            expect(array_keys($spell))->toBe(['club', 'start', 'end', 'loan'])
                ->and($clubs)->toHaveKey($spell['club']);
        }
    }
});

it('writes byte-identical files when run twice on the same answers', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();
    $first = fetchedFiles($this->out);
    runCatalogueFetch();

    expect(fetchedFiles($this->out))->toBe($first);
});

it('asks one SPARQL query per sitelink range and everything else through wbgetentities, at most 50 ids each', function (array $options, array $ranges, bool $withDyche) {
    fakeCatalogueWikidata();

    runCatalogueFetch($options);

    $sparql = [];
    $lookups = [];
    foreach (catalogueFetchRequests() as $request) {
        if (str_starts_with($request->url(), 'https://query.wikidata.org/sparql?')) {
            if (str_contains((string) $request['query'], 'wdt:P106')) {
                $sparql[] = (string) $request['query'];
            } else {
                $lookups[] = (string) $request['query'];
            }

            continue;
        }
        expect($request->url())->toStartWith('https://www.wikidata.org/w/api.php?')
            ->and($request['action'])->toBe('wbgetentities')
            ->and(count(explode('|', (string) $request['ids'])))->toBeLessThanOrEqual(50);
    }
    expect($sparql)->toHaveCount(count($ranges));
    foreach ($ranges as $i => $range) {
        expect($sparql[$i])->toContain('wdt:P106 wd:Q937857')->toContain($range);
    }
    // The national-team lookup: at most one query per LOOKUP_BATCH nations, each nation asked once.
    expect($lookups)->not->toBeEmpty();
    $asked = [];
    foreach ($lookups as $query) {
        preg_match('/VALUES \?nation \{ ([^}]*) \}/', $query, $values);
        $nations = array_map(fn (string $v) => mb_substr($v, 3), explode(' ', $values[1]));
        expect($query)->toBe(CatalogueFetcher::nationalTeamQuery($nations))
            ->and(count($nations))->toBeLessThanOrEqual(CatalogueFetcher::LOOKUP_BATCH);
        $asked = [...$asked, ...$nations];
    }
    expect($asked)->toBe(array_values(array_unique($asked)));
    expect(array_key_exists('Q10599', fetchedRows('people')))->toBe($withDyche);
})->with([
    'default threshold 30' => [[], ['FILTER(?sitelinks >= 30 && ?sitelinks < 40)', 'FILTER(?sitelinks >= 40 && ?sitelinks < 60)', 'FILTER(?sitelinks >= 60)'], true],
    '--min-sitelinks=40' => [['--min-sitelinks' => '40'], ['FILTER(?sitelinks >= 40 && ?sitelinks < 50)', 'FILTER(?sitelinks >= 50 && ?sitelinks < 70)', 'FILTER(?sitelinks >= 70)'], false],
]);

it('keeps clubs, never national, youth or reserve teams, and no spell to them', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    $clubs = fetchedRows('clubs');
    expect($clubs)->toHaveKeys(['Q7156', 'Q8682', 'Q18656', 'Q75729', 'Q1543', 'Q522899', 'Q3558590', 'Q65070115'])
        ->not->toHaveKey('Q267245')->not->toHaveKey('Q7579547')->not->toHaveKey('Q47762')
        ->not->toHaveKey('Q204238')->not->toHaveKey('Q3590758')->not->toHaveKey('Q23848735')
        ->not->toHaveKey('Q1387375');

    expect(fetchedRow('people', 'Q11571')['spells'])->toBe([
        ['club' => 'Q3434146', 'start' => '1992', 'end' => '1995', 'loan' => false],
        ['club' => 'Q216459', 'start' => '1995', 'end' => '1997', 'loan' => false],
        ['club' => 'Q75729', 'start' => '2002', 'end' => '2003', 'loan' => false],
        ['club' => 'Q18656', 'start' => '2003', 'end' => '2009', 'loan' => false],
        ['club' => 'Q8682', 'start' => '2009', 'end' => '2018', 'loan' => false],
        ['club' => 'Q1422', 'start' => '2018', 'end' => '2021-08-26', 'loan' => false],
        ['club' => 'Q18656', 'start' => '2021-08-27', 'end' => '2022-11-22', 'loan' => false],
        ['club' => 'Q482764', 'start' => '2023-01', 'end' => null, 'loan' => false],
    ]);
    // Women's clubs count as clubs.
    expect(collect(fetchedRow('people', 'Q4721366')['spells'])->pluck('club')->unique()->sort()->values()->all())
        ->toBe(['Q3558590', 'Q5010402', 'Q522899', 'Q592748', 'Q65070115']);
});

it('gives people a nation from P1532, else from a single P27, else none', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    $people = fetchedRows('people');
    expect($people['Q10520']['nation'])->toBe('Q21') // P1532 England, P27 United Kingdom
        ->and($people['Q11571']['nation'])->toBe('Q45')
        ->and($people['Q10599']['nation'])->toBe('Q145') // no P1532, one P27
        ->and($people['Q31442']['nation'])->toBeNull(); // no P1532, two P27
    expect(fetchedRows('nations'))->toHaveKeys(['Q21', 'Q45', 'Q145']);
});

/** A recorded nation answered under the synthetic QID Q90000002, the way wbgetentities answers a redirected (merged) id. */
function redirectedNation(string $target): Closure
{
    return fn (array $none, array $recorded) => [...$recorded[$target], 'redirects' => ['from' => 'Q90000002', 'to' => $target]];
}

/** @return array<string, mixed> a best item statement of $property */
function itemStatement(string $property, string $qid): array
{
    return ['mainsnak' => ['snaktype' => 'value', 'property' => $property, 'datavalue' => ['value' => ['id' => $qid], 'type' => 'wikibase-entityid']], 'rank' => 'normal'];
}

it('gives a person the target of a redirected P1532 nation', function () {
    // Synthetic: Sean Dyche (no P1532 on Wikidata) given the P1532 Q90000002, which Wikidata answers as merged into
    // England (Q21).
    fakeCatalogueWikidata([
        'Q90000002' => redirectedNation('Q21'),
        'Q10599' => function (array $person) {
            $person['claims']['P1532'] = [itemStatement('P1532', 'Q90000002')];

            return $person;
        },
    ]);

    $output = runCatalogueFetch();

    expect(fetchedRow('people', 'Q10599')['nation'])->toBe('Q21')
        ->and(fetchedRows('nations'))->toHaveKey('Q21')->not->toHaveKey('Q90000002')
        ->and($output)->not->toContain('Q90000002');
    expect(CatalogueSnapshot::load($this->out)->errors())->toBe([]);
});

it('gives the FIFA code of a national team to the target of its redirected nation', function (Closure $change) {
    // Synthetic: Saudi Arabia's two national teams in the recordings (Q189723, Q3873541) name their nation by
    // Q90000002, which Wikidata answers as merged into Saudi Arabia (Q851); Q851 has no P3441 of its own.
    fakeCatalogueWikidata(['Q90000002' => redirectedNation('Q851'), 'Q189723' => $change, 'Q3873541' => $change]);

    runCatalogueFetch();

    expect(fetchedRow('nations', 'Q851')['fifa_code'])->toBe('KSA')
        ->and(fetchedRows('nations'))->not->toHaveKey('Q90000002');
})->with([
    'P1532' => [function (array $team) {
        $team['claims']['P1532'] = [itemStatement('P1532', 'Q90000002')];

        return $team;
    }],
    'P17, without P1532' => [function (array $team) {
        unset($team['claims']['P1532']);
        foreach (array_keys($team['claims']['P31']) as $i) {
            unset($team['claims']['P31'][$i]['qualifiers']);
        }
        $team['claims']['P17'] = [itemStatement('P17', 'Q90000002')];

        return $team;
    }],
]);

it('maps positions to the four groups and leaves the rest null', function () {
    fakeCatalogueWikidata();

    expect(runCatalogueFetch())->toMatch('/Q65658786\s*\|\s*left-back\s*\|\s*1/')
        ->not->toContain('inverted winger');

    $positions = collect(fetchedRows('people'))->map(fn (array $p) => $p['position'])->all();
    expect($positions)->toBe([
        'Q10520' => 'midfielder',
        'Q10599' => 'defender',
        'Q11571' => 'midfielder', // wing half is the first best P413, forward the second
        'Q31442' => 'forward',
        'Q68060' => 'goalkeeper',
        'Q184586' => 'midfielder', // wing half
        'Q265646' => null, // left-back (a handball position) has no P279
        'Q3945419' => 'midfielder', // inverted winger, on PositionResolver::OVERRIDES
        'Q4721366' => 'midfielder',
    ]);
});

it('marks loans and keeps the dates at Wikidata precision', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    expect(fetchedRow('people', 'Q10520'))->toMatchArray(['name' => 'David Beckham', 'born' => '1975-05-02'])
        ->and(collect(fetchedRow('people', 'Q10520')['spells'])->where('club', 'Q1543')->values()->all())->toBe([
            ['club' => 'Q1543', 'start' => '2009-01-07', 'end' => '2009-07', 'loan' => true],
            ['club' => 'Q1543', 'start' => '2010-01', 'end' => '2010-03', 'loan' => true],
        ])
        ->and(fetchedRow('people', 'Q10599')['spells'])->toBe([
            ['club' => 'Q19490', 'start' => '1989', 'end' => '1990', 'loan' => false],
            ['club' => 'Q48935', 'start' => '1990', 'end' => '1997', 'loan' => false],
            ['club' => 'Q19456', 'start' => '1997', 'end' => '1999', 'loan' => false],
            ['club' => 'Q18520', 'start' => '1999', 'end' => '1999', 'loan' => true],
            ['club' => 'Q19487', 'start' => '1999', 'end' => '2002', 'loan' => false],
            ['club' => 'Q2714', 'start' => '2002', 'end' => '2005', 'loan' => false],
            ['club' => 'Q48945', 'start' => '2005', 'end' => '2007', 'loan' => false],
        ])
        // The first best date of birth of two.
        ->and(fetchedRow('people', 'Q68060')['born'])->toBe('1978-01-28');
});

it('keeps clubs of generic classes that play association football, and moves the spells of a multi-sports club to its football club', function () {
    // Sean Dyche never played in Argentina or Greece: the spells are added to his recorded item for this test.
    $spell = fn (string $club, string $from, string $to) => [
        'mainsnak' => ['snaktype' => 'value', 'property' => 'P54', 'datavalue' => ['value' => ['id' => $club], 'type' => 'wikibase-entityid']],
        'rank' => 'normal',
        'qualifiers' => [
            'P580' => [['snaktype' => 'value', 'property' => 'P580', 'datavalue' => ['value' => ['time' => "+{$from}-00-00T00:00:00Z", 'precision' => 9], 'type' => 'time']]],
            'P582' => [['snaktype' => 'value', 'property' => 'P582', 'datavalue' => ['value' => ['time' => "+{$to}-00-00T00:00:00Z", 'precision' => 9], 'type' => 'time']]],
        ],
    ];
    fakeCatalogueWikidata(['Q10599' => function (array $person) use ($spell) {
        $person['claims']['P54'][] = $spell('Q170703', '2001', '2003');
        $person['claims']['P54'][] = $spell('Q2819143', '2004', '2005');
        $person['claims']['P54'][] = $spell('Q201584', '2004', '2005');

        return $person;
    }]);

    $output = runCatalogueFetch();

    $clubs = fetchedRows('clubs');
    $spells = array_values(array_filter(
        fetchedRow('people', 'Q10599')['spells'],
        fn (array $s) => in_array($s['club'], ['Q170703', 'Q2819143', 'Q201584'], true),
    ));
    expect($clubs)->toHaveKeys(['Q170703', 'Q201584'])
        ->and($clubs)->not->toHaveKey('Q2819143')
        ->and($clubs['Q170703']['name'])->toBe('Boca Juniors')
        ->and($spells)->toBe([
            ['club' => 'Q170703', 'start' => '2001', 'end' => '2003', 'loan' => false],
            ['club' => 'Q201584', 'start' => '2004', 'end' => '2005', 'loan' => false],
        ])
        ->and($output)->toContain('Skipped team Q2819143 (A.E.K.): its spells go to its football club Q201584')
        ->and($output)->not->toContain('Skipped team Q170703');
});

it('cuts a day that is not in the calendar to its month and reports it', function () {
    // Wikidata holds such dates (2026-11-29: Q188746's spell from 2014-02-29, Q11860513's to 2016-06-31).
    fakeCatalogueWikidata(['Q10599' => function (array $person) {
        $person['claims']['P569'][0]['mainsnak']['datavalue']['value']['time'] = '+1971-06-31T00:00:00Z';

        return $person;
    }]);

    expect(runCatalogueFetch())->toContain('Skipped day of Q10599: 1971-06-31 is not a calendar date, 1971-06 kept');

    expect(fetchedRow('people', 'Q10599')['born'])->toBe('1971-06');
});

it('leaves out and reports a date, year or capacity the snapshot does not accept', function (string $qid, Closure $change, string $line, Closure $check) {
    // Synthetic values on recorded items: Wikidata times can have a negative or five-digit year or month 00, and a
    // quantity any signed amount; CatalogueSnapshot accepts none of them.
    fakeCatalogueWikidata([$qid => $change]);

    expect(runCatalogueFetch())->toContain("Skipped {$line}");

    $check();
    expect(CatalogueSnapshot::load($this->out)->errors())->toBe([]);
})->with([
    'negative date of birth' => [
        'Q10599',
        function (array $person) {
            $person['claims']['P569'][0]['mainsnak']['datavalue']['value']['time'] = '-1971-06-28T00:00:00Z';

            return $person;
        },
        'date of Q10599: -1971-06-28 is not a YYYY-MM-DD, YYYY-MM or YYYY date, left out',
        fn () => expect(fetchedRow('people', 'Q10599')['born'])->toBeNull(),
    ],
    'five-digit year of a spell start' => [
        'Q10599',
        function (array $person) {
            foreach ($person['claims']['P54'] as $i => $statement) {
                if ($statement['mainsnak']['datavalue']['value']['id'] === 'Q19490') {
                    $person['claims']['P54'][$i]['qualifiers']['P580'][0]['datavalue']['value']['time'] = '+12000-00-00T00:00:00Z';
                }
            }

            return $person;
        },
        'date of Q10599: 12000 is not a YYYY-MM-DD, YYYY-MM or YYYY date, left out',
        fn () => expect(collect(fetchedRow('people', 'Q10599')['spells'])->firstWhere('club', 'Q19490'))
            ->toBe(['club' => 'Q19490', 'start' => null, 'end' => '1990', 'loan' => false]),
    ],
    'month 00 at month precision' => [
        'Q10599',
        function (array $person) {
            $person['claims']['P569'][0]['mainsnak']['datavalue']['value']['time'] = '+1971-00-00T00:00:00Z';
            $person['claims']['P569'][0]['mainsnak']['datavalue']['value']['precision'] = 10;

            return $person;
        },
        'month of Q10599: 1971-00 has month 00, not 01 to 12, 1971 kept',
        fn () => expect(fetchedRow('people', 'Q10599')['born'])->toBe('1971'),
    ],
    'negative capacity' => [
        'Q159848',
        function (array $stadium) {
            foreach (array_keys($stadium['claims']['P1083']) as $i) {
                $stadium['claims']['P1083'][$i]['mainsnak']['datavalue']['value']['amount'] = '-1';
            }

            return $stadium;
        },
        'capacity of Q159848: -1 is not from 0 to '.CatalogueSnapshot::CAPACITY_MAX.', left out',
        fn () => expect(fetchedRow('stadiums', 'Q159848')['capacity'])->toBeNull(),
    ],
    'capacity over the column' => [
        'Q159848',
        function (array $stadium) {
            foreach (array_keys($stadium['claims']['P1083']) as $i) {
                $stadium['claims']['P1083'][$i]['mainsnak']['datavalue']['value']['amount'] = '+4294967296';
            }

            return $stadium;
        },
        'capacity of Q159848: 4294967296 is not from 0 to '.CatalogueSnapshot::CAPACITY_MAX.', left out',
        fn () => expect(fetchedRow('stadiums', 'Q159848')['capacity'])->toBeNull(),
    ],
    'opened year over smallint' => [
        'Q159848',
        function (array $stadium) {
            $stadium['claims']['P1619'][0]['mainsnak']['datavalue']['value']['time'] = '+40000-09-24T00:00:00Z';

            return $stadium;
        },
        'opened_year of Q159848: 40000 is not from '.CatalogueSnapshot::YEAR_MIN.' to '.CatalogueSnapshot::YEAR_MAX.', left out',
        fn () => expect(fetchedRow('stadiums', 'Q159848')['opened_year'])->toBeNull(),
    ],
    'founded year under smallint' => [
        'Q7156',
        function (array $club) {
            $club['claims']['P571'][0]['mainsnak']['datavalue']['value']['time'] = '-40000-11-29T00:00:00Z';

            return $club;
        },
        'founded_year of Q7156: -40000 is not from '.CatalogueSnapshot::YEAR_MIN.' to '.CatalogueSnapshot::YEAR_MAX.', left out',
        fn () => expect(fetchedRow('clubs', 'Q7156')['founded_year'])->toBeNull(),
    ],
    'home venue year over smallint' => [
        'Q7156',
        function (array $club) {
            $club['claims']['P115'][0]['qualifiers']['P580'][0]['datavalue']['value']['time'] = '+99999-12-08T00:00:00Z';

            return $club;
        },
        'from_year of Q7156 at Q9368373: 99999 is not from '.CatalogueSnapshot::YEAR_MIN.' to '.CatalogueSnapshot::YEAR_MAX.', left out',
        // A from_year of null sorts last.
        fn () => expect(collect(fetchedRow('clubs', 'Q7156')['stadiums'])->firstWhere('stadium', 'Q9368373'))
            ->toBe(['stadium' => 'Q9368373', 'from_year' => null, 'to_year' => 1900]),
    ],
]);

it('refuses a pack QID that Wikidata redirects to another item, before the people queries', function (string $target, string $name) {
    // Synthetic: the pack names its entity by Q90000001, which Wikidata answers as merged into the recorded $target,
    // the way wbgetentities answers a redirected id (under the id asked for, with the target's id and redirects).
    $pack = File::get(FETCH_FIXTURES.'/pack/entities.json');
    File::ensureDirectoryExists($this->packDir);
    File::put("{$this->packDir}/entities.json", str_replace("\"qid\": \"{$target}\"", '"qid": "Q90000001"', $pack));
    config(['content.path' => $this->packDir]);
    fakeCatalogueWikidata(['Q90000001' => fn (array $none, array $recorded) => [
        ...$recorded[$target],
        'redirects' => ['from' => 'Q90000001', 'to' => $target],
    ]]);

    $this->artisan('catalogue:fetch', ['--path' => $this->out])
        ->expectsOutputToContain("entities.json: \"Q90000001\" ({$name}) redirects to \"{$target}\" on Wikidata (merged items)")
        ->assertFailed();

    expect(File::exists($this->out))->toBeFalse()
        ->and(collect(catalogueFetchRequests())->filter(fn (Request $r) => str_starts_with($r->url(), 'https://query.wikidata.org/'))->all())->toBe([]);
})->with([
    'person' => ['Q68060', 'Gianluigi Buffon'],
    'club' => ['Q7156', 'Barcelona'],
    'stadium' => ['Q159848', 'Camp Nou'],
    'nation' => ['Q21', 'England'],
]);

it('writes no fee or market value anywhere', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    foreach (fetchedFiles($this->out) as $content) {
        expect($content)->not->toContain('fee')->not->toContain('market')->not->toContain('P2130');
    }
});

it('fills club and stadium fields, with every home venue statement of FC Barcelona', function () {
    fakeCatalogueWikidata();

    expect(runCatalogueFetch())->toContain('Skipped stadium Q12305088: no English label');

    expect(fetchedRow('clubs', 'Q7156'))->toBe([
        'qid' => 'Q7156',
        'name' => 'FC Barcelona',
        'nation' => 'Q29',
        'city' => 'Barcelona',
        'founded_year' => 1899,
        'stadiums' => [
            ['stadium' => 'Q9368373', 'from_year' => 1899, 'to_year' => 1900],
            ['stadium' => 'Q12305087', 'from_year' => 1900, 'to_year' => 1901],
            ['stadium' => 'Q12305089', 'from_year' => 1905, 'to_year' => 1909],
            ['stadium' => 'Q1030045', 'from_year' => 1909, 'to_year' => 1922],
            ['stadium' => 'Q918580', 'from_year' => 1922, 'to_year' => 1957],
            ['stadium' => 'Q159848', 'from_year' => 1957, 'to_year' => 2023],
            ['stadium' => 'Q275715', 'from_year' => 2023, 'to_year' => 2025],
            ['stadium' => 'Q275715', 'from_year' => 2025, 'to_year' => 2025],
            ['stadium' => 'Q29043488', 'from_year' => 2025, 'to_year' => 2025],
            ['stadium' => 'Q159848', 'from_year' => 2025, 'to_year' => null],
        ],
    ]);
    expect(fetchedRow('clubs', 'Q1543'))->toMatchArray(['name' => 'AC Milan', 'nation' => 'Q38', 'city' => 'Milan', 'founded_year' => 1899]);

    // Capacity of the preferred P1083 statement; city is the English label of P131.
    expect(fetchedRow('stadiums', 'Q159848'))->toBe([
        'qid' => 'Q159848',
        'name' => 'Camp Nou',
        'nation' => 'Q29',
        'city' => 'La Maternitat i Sant Ramon',
        'capacity' => 105000,
        'opened_year' => 1957,
    ]);
    // The 1901-1905 ground has no English label.
    expect(fetchedRows('stadiums'))->not->toHaveKey('Q12305088');
});

it('takes FIFA codes from the national teams, which add no nation themselves, and from the lookup', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    $codes = collect(fetchedRows('nations'))->map(fn (array $n) => $n['fifa_code'])->all();
    expect($codes)->toMatchArray([
        'Q21' => 'ENG', 'Q25' => 'WAL', 'Q29' => 'ESP', 'Q38' => 'ITA', 'Q45' => 'POR', 'Q851' => 'KSA',
        'Q145' => null, 'Q20' => 'NOR',
    ]);
    // Alexia Putellas played for Catalonia's women's team (Q20977930), but no person, club or stadium is Catalan.
    expect(fetchedRows('nations'))->not->toHaveKey('Q5705');
});

it('drops a FIFA code two nations claim from both', function () {
    // The United Kingdom (Sean Dyche's only P27) given Spain's code: both nations lose it.
    fakeCatalogueWikidata(['Q145' => function (array $nation) {
        $nation['claims']['P3441'] = [[
            'mainsnak' => ['snaktype' => 'value', 'property' => 'P3441', 'datavalue' => ['value' => 'ESP', 'type' => 'string']],
            'rank' => 'normal',
        ]];

        return $nation;
    }]);

    expect(runCatalogueFetch())->toContain('FIFA code dropped: ESP: claimed by Q29, Q145');

    expect(fetchedRow('nations', 'Q29')['fifa_code'])->toBeNull()
        ->and(fetchedRow('nations', 'Q145')['fifa_code'])->toBeNull()
        ->and(fetchedRow('nations', 'Q21')['fifa_code'])->toBe('ENG');
});

/** @return array<string, mixed> a best P463 (member of) statement, ended in $ended when given */
function memberOf(string $qid, ?string $ended = null): array
{
    $statement = itemStatement('P463', $qid);
    if ($ended !== null) {
        $statement['qualifiers']['P582'] = [['snaktype' => 'value', 'property' => 'P582', 'datavalue' => ['value' => ['time' => "+{$ended}-00-00T00:00:00Z", 'precision' => 9], 'type' => 'time']]];
    }

    return $statement;
}

it('gives a nation the confederation its national teams\' association is a member of', function () {
    fakeCatalogueWikidata();

    $output = runCatalogueFetch();

    $nations = collect(fetchedRows('nations'))->map(fn (array $n) => [$n['fifa_code'], $n['confederation']])->all();
    // England (Q21): Q47762 -> P127 The Football Association (Q9500) -> P463 UEFA (Q35572). Norway (Q20), a pack
    // nation no player's P54 reaches, through the national-team lookup.
    expect($nations)->toMatchArray([
        'Q21' => ['ENG', 'UEFA'], 'Q25' => ['WAL', 'UEFA'], 'Q29' => ['ESP', 'UEFA'], 'Q38' => ['ITA', 'UEFA'],
        'Q45' => ['POR', 'UEFA'], 'Q851' => ['KSA', 'AFC'], 'Q20' => ['NOR', 'UEFA'], 'Q145' => [null, null],
    ])
        ->and($output)->toContain('No confederation: Q145 (United Kingdom): no national team with a current confederation membership')
        ->and($output)->not->toContain('No confederation: Q21 ');
    expect(CatalogueSnapshot::load($this->out)->errors())->toBe([]);
});

it('takes the confederation from P463 on the team itself too', function () {
    // Synthetic: Saudi Arabia's teams without their P127, the senior team given P463 AFC itself (5 UEFA men's teams
    // carry P463 directly on 2026-11-29).
    $withoutOwner = function (array $team) {
        unset($team['claims']['P127']);

        return $team;
    };
    fakeCatalogueWikidata([
        'Q189723' => function (array $team) use ($withoutOwner) {
            $team = $withoutOwner($team);
            $team['claims']['P463'] = [memberOf('Q83276')];

            return $team;
        },
        'Q3873541' => $withoutOwner,
    ]);

    runCatalogueFetch();

    expect(fetchedRow('nations', 'Q851')['confederation'])->toBe('AFC');
});

it('ignores a confederation membership that ended, and keeps none when two are current', function (Closure $member, ?string $expected, ?string $line) {
    // Synthetic: The Football Association (Q9500) given a second P463 (Football Australia's OFC membership ended in 2006).
    fakeCatalogueWikidata(['Q9500' => function (array $fa) use ($member) {
        $fa['claims']['P463'][] = $member();

        return $fa;
    }]);

    $output = runCatalogueFetch();

    expect(fetchedRow('nations', 'Q21')['confederation'])->toBe($expected)
        ->and(fetchedRow('nations', 'Q21')['fifa_code'])->toBe('ENG');
    if ($line === null) {
        expect($output)->not->toContain('No confederation: Q21 ');
    } else {
        expect($output)->toContain($line);
    }
})->with([
    'OFC, ended in 2006' => [fn () => memberOf('Q180344', '2006'), 'UEFA', null],
    'AFC, current' => [fn () => memberOf('Q83276'), null, 'No confederation: Q21 (England): several confederations AFC, UEFA, none kept'],
    'AFC, deprecated' => [fn () => [...memberOf('Q83276'), 'rank' => 'deprecated'], 'UEFA', null],
]);

it('reads every non-deprecated P463, so a preferred FIFA membership does not hide a normal-rank confederation', function () {
    // Synthetic: The Football Association (Q9500) with its P463 FIFA (Q253414) preferred; P463 UEFA (Q35572) stays
    // normal.
    fakeCatalogueWikidata(['Q9500' => function (array $fa) {
        foreach ($fa['claims']['P463'] as $i => $statement) {
            if (WikidataItems::item($statement) === 'Q253414') {
                $fa['claims']['P463'][$i]['rank'] = 'preferred';
            }
        }

        return $fa;
    }]);

    $output = runCatalogueFetch();

    expect(fetchedRow('nations', 'Q21')['confederation'])->toBe('UEFA')
        ->and($output)->not->toContain('No confederation: Q21 ');
});

it('finds the national team of a nation no player\'s P54 reaches through the lookup, never a team of another nation', function (string $nation, ?string $code, ?string $confederation, ?string $line) {
    // Synthetic: Sean Dyche given P1532 $nation. Tanzania's lookup also answers the Zanzibar national team (Q690468:
    // P17 Tanzania, P1532 Zanzibar, ZAN), which is not Tanzania's. Northern Cyprus's code NCY is on NON_FIFA_CODES.
    fakeCatalogueWikidata(['Q10599' => function (array $person) use ($nation) {
        $person['claims']['P1532'] = [itemStatement('P1532', $nation)];

        return $person;
    }]);

    $output = runCatalogueFetch();

    expect(fetchedRow('people', 'Q10599')['nation'])->toBe($nation)
        ->and(fetchedRow('nations', $nation))->toMatchArray(['fifa_code' => $code, 'confederation' => $confederation]);
    if ($line !== null) {
        expect($output)->toContain($line);
    }
    expect(CatalogueSnapshot::load($this->out)->errors())->toBe([]);
})->with([
    'Malta' => ['Q233', 'MLT', 'UEFA', null],
    'Tanzania, not Zanzibar' => ['Q924', 'TAN', 'CAF', null],
    'Northern Cyprus' => ['Q23681', null, null, 'FIFA code dropped: NCY of Q23681 (Northern Cyprus): not a FIFA code ('.CatalogueFetcher::NON_FIFA_CODES['NCY'].'), left out'],
    'Monaco' => ['Q235', null, null, 'FIFA code dropped: MCO of Q235 (Monaco): not a FIFA code ('.CatalogueFetcher::NON_FIFA_CODES['MCO'].'), left out'],
]);

it('never gives a nation a code on NON_FIFA_CODES', function () {
    // Synthetic: the United Kingdom national association football team (Q918214, P1532 United Kingdom, no P3441 on
    // 2026-11-29), which the lookup answers for the United Kingdom, given GBR.
    fakeCatalogueWikidata(['Q918214' => function (array $team) {
        $team['claims']['P3441'] = [['mainsnak' => ['snaktype' => 'value', 'property' => 'P3441', 'datavalue' => ['value' => 'GBR', 'type' => 'string']], 'rank' => 'normal']];

        return $team;
    }]);

    expect(runCatalogueFetch())->toContain('FIFA code dropped: GBR of Q145 (United Kingdom): not a FIFA code ('.CatalogueFetcher::NON_FIFA_CODES['GBR'].'), left out');

    expect(fetchedRow('nations', 'Q145')['fifa_code'])->toBeNull();
    foreach (CatalogueFetcher::NON_FIFA_CODES as $code => $reason) {
        expect($code)->toMatch('/^[A-Z]{3}$/')->and($reason)->not->toBe('');
    }
});

/** @return array<string, mixed> a best P3441 (FIFA country code) statement */
function fifaCodeStatement(string $code): array
{
    return ['mainsnak' => ['snaktype' => 'value', 'property' => 'P3441', 'datavalue' => ['value' => $code, 'type' => 'string']], 'rank' => 'normal'];
}

it('falls back to the national teams\' code when the nation\'s own P3441 is on NON_FIFA_CODES', function () {
    // Synthetic: Malta (Q233, no P3441 of its own on 2026-11-29) given its own P3441 GBR, and Sean Dyche given P1532
    // Malta; the lookup answers Malta's national teams, which hold MLT.
    fakeCatalogueWikidata([
        'Q233' => function (array $nation) {
            $nation['claims']['P3441'] = [fifaCodeStatement('GBR')];

            return $nation;
        },
        'Q10599' => function (array $person) {
            $person['claims']['P1532'] = [itemStatement('P1532', 'Q233')];

            return $person;
        },
    ]);

    expect(runCatalogueFetch())->toContain('FIFA code dropped: GBR of Q233 (Malta): not a FIFA code ('.CatalogueFetcher::NON_FIFA_CODES['GBR'].'), left out');

    expect(fetchedRow('nations', 'Q233'))->toMatchArray(['fifa_code' => 'MLT', 'confederation' => 'UEFA']);
});

it('looks up the national teams of a nation whose players\' national teams give no code or no confederation', function (string $teamQid, Closure $team, ?string $line) {
    // Synthetic: Sean Dyche given P1532 Malta (Q233) and a P54 statement for one of Malta's national teams, so Malta
    // has a national team from P54 and is no longer a nation the lookup asks for only because it has none. The men's
    // team Q188782 holds MLT and is owned by the Malta Football Association (Q728575, P463 UEFA); the women's team
    // Q65164317 (P17 Malta) has no P3441, no P127 and no P463 on 2026-11-29.
    fakeCatalogueWikidata([
        'Q10599' => function (array $person) use ($teamQid) {
            $person['claims']['P1532'] = [itemStatement('P1532', 'Q233')];
            $person['claims']['P54'][] = itemStatement('P54', $teamQid);

            return $person;
        },
        $teamQid => $team,
    ]);

    $output = runCatalogueFetch();

    expect(fetchedRow('nations', 'Q233'))->toMatchArray(['fifa_code' => 'MLT', 'confederation' => 'UEFA']);
    $lookups = collect(catalogueFetchRequests())
        ->filter(fn (Request $r) => str_starts_with($r->url(), 'https://query.wikidata.org/sparql?') && str_contains((string) $r['query'], 'VALUES ?nation'))
        ->filter(fn (Request $r) => preg_match('/VALUES \?nation \{[^}]*\bwd:Q233\b[^}]*\}/', (string) $r['query']) === 1);
    expect($lookups)->toHaveCount(1);
    if ($line !== null) {
        expect($output)->toContain($line);
    }
    // A national team is never a spell.
    expect(collect(fetchedRow('people', 'Q10599')['spells'])->pluck('club')->all())->not->toContain($teamQid);
    expect(CatalogueSnapshot::load($this->out)->errors())->toBe([]);
})->with([
    'no code and no confederation' => ['Q65164317', fn (array $team) => $team, null],
    'a code and no confederation' => ['Q188782', function (array $team) {
        unset($team['claims']['P127']);

        return $team;
    }, null],
    'a confederation and no code' => ['Q188782', function (array $team) {
        unset($team['claims']['P3441']);

        return $team;
    }, null],
    'only a code on NON_FIFA_CODES' => ['Q188782', function (array $team) {
        $team['claims']['P3441'] = [fifaCodeStatement('NCY')];

        return $team;
    }, 'FIFA code dropped: NCY of Q233 (Malta): not a FIFA code ('.CatalogueFetcher::NON_FIFA_CODES['NCY'].'), left out'],
]);

it('maps the six confederation items and never FIFA', function () {
    expect(array_map(fn (Confederation $c) => $c->value, CatalogueFetcher::CONFEDERATIONS))->toBe([
        'Q35572' => 'UEFA', 'Q58733' => 'CONMEBOL', 'Q160549' => 'CONCACAF', 'Q168360' => 'CAF', 'Q83276' => 'AFC', 'Q180344' => 'OFC',
    ])
        ->and(CatalogueFetcher::CONFEDERATIONS)->not->toHaveKey('Q253414')
        ->and(count(CatalogueFetcher::CONFEDERATIONS))->toBe(count(Confederation::cases()));
});

it('gives clubs and stadiums the first nation their P131 chain reaches, else their P17', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    $clubs = fetchedRows('clubs');
    $stadiums = fetchedRows('stadiums');
    // P17 United Kingdom for all four. Manchester United's headquarters: Manchester, Manchester, Greater Manchester,
    // North West England, England. Old Trafford's P131 holds England itself. Cardiff City's P1532 is England (the
    // league it plays in); Cardiff is in Wales.
    expect($clubs['Q18656']['nation'])->toBe('Q21')
        ->and($stadiums['Q83457']['nation'])->toBe('Q21')
        ->and($clubs['Q18662']['nation'])->toBe('Q25')
        ->and($stadiums['Q867902']['nation'])->toBe('Q25')
        // No nation of a person or the pack on the chain: P17.
        ->and($clubs['Q483020']['nation'])->toBe('Q142')
        ->and($clubs['Q7156']['nation'])->toBe('Q29');
});

it('walks up from the home venues of a club without headquarters', function () {
    // Manchester United without its P159: Old Trafford's P131 still reaches England.
    fakeCatalogueWikidata(['Q18656' => function (array $club) {
        unset($club['claims']['P159']);

        return $club;
    }]);

    runCatalogueFetch();

    expect(fetchedRow('clubs', 'Q18656'))->toMatchArray(['nation' => 'Q21', 'city' => null]);
});

it('walks past a nation without a FIFA code', function () {
    // Alexia Putellas given Catalonia as country for sport: Catalonia is a nation, Barcelona's clubs stay Spanish.
    fakeCatalogueWikidata(['Q4721366' => function (array $person) {
        $person['claims']['P1532'] = [[
            'mainsnak' => ['snaktype' => 'value', 'property' => 'P1532', 'datavalue' => ['value' => ['entity-type' => 'item', 'numeric-id' => 5705, 'id' => 'Q5705'], 'type' => 'wikibase-entityid']],
            'rank' => 'normal',
        ]];

        return $person;
    }]);

    runCatalogueFetch();

    expect(fetchedRow('people', 'Q4721366')['nation'])->toBe('Q5705')
        ->and(fetchedRow('nations', 'Q5705')['fifa_code'])->toBeNull()
        ->and(fetchedRow('clubs', 'Q7156')['nation'])->toBe('Q29')
        ->and(fetchedRow('clubs', 'Q522899')['nation'])->toBe('Q29');
});

it('puts every pack entity in the file of its pack kind', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    expect(fetchedRows('people'))->toHaveKeys(['Q68060', 'Q265646'])
        ->and(fetchedRows('clubs'))->toHaveKey('Q7156')
        ->and(fetchedRows('nations'))->toHaveKeys(['Q21', 'Q20'])
        ->and(fetchedRows('stadiums'))->toHaveKey('Q159848');
    // Anja Andersen is not a P106 footballer item (not in the SPARQL answer), only in the pack.
    expect(fetchedRow('people', 'Q265646'))->toMatchArray(['name' => 'Anja Andersen', 'nation' => 'Q35', 'spells' => []]);
});

it('reports the P31 classes of skipped teams', function () {
    fakeCatalogueWikidata();

    // Anja Andersen's two teams are handball teams (Q10517054).
    expect(runCatalogueFetch())->toMatch('/Q10517054\s*\|\s*handball team\s*\|\s*2/')
        ->toContain('Skipped team Q1387375 (Ikast Håndbold): P31 class not recognised (Q10517054)');
});

it('raises the PHP memory limit for the fetch', function () {
    fakeCatalogueWikidata();
    $limit = ini_get('memory_limit');

    try {
        runCatalogueFetch();

        expect(ini_get('memory_limit'))->toBe(App\Console\Commands\CatalogueFetch::MEMORY_LIMIT);
    } finally {
        ini_set('memory_limit', (string) $limit);
    }
});

it('refuses outside the local and testing environments, before any request', function () {
    Http::fake();
    $this->app['env'] = 'production';

    $this->artisan('catalogue:fetch', ['--path' => $this->out])
        ->expectsOutputToContain('catalogue:fetch runs only locally')
        ->assertFailed();

    Http::assertNothingSent();
    expect(File::exists($this->out))->toBeFalse();
});

it('refuses an invalid --min-sitelinks, before any request', function (string $value) {
    Http::fake();

    $this->artisan('catalogue:fetch', ['--path' => $this->out, '--min-sitelinks' => $value])
        ->expectsOutputToContain('--min-sitelinks must be a positive whole number')
        ->assertFailed();

    Http::assertNothingSent();
    expect(File::exists($this->out))->toBeFalse();
})->with(['zero' => '0', 'text' => 'many', 'negative' => '-5']);

it('refuses a people query answer without rows and writes nothing', function () {
    fakeCatalogueWikidata(sparqlRows: []);

    $this->artisan('catalogue:fetch', ['--path' => $this->out])
        ->expectsOutputToContain('no footballers')
        ->assertFailed();

    expect(File::exists($this->out))->toBeFalse();
});

it('keeps a reviewed QID and reason per quarantined item', function () {
    expect(CatalogueFetcher::QUARANTINED)->not->toBeEmpty();
    foreach (CatalogueFetcher::QUARANTINED as $qid => $reason) {
        expect($qid)->toMatch('/^Q[1-9]\d*$/')
            ->and($reason)->toBeString()->not->toBe('');
    }
});

it('leaves a quarantined item out of the snapshot with the spells and club stadiums that point at it, and reports it', function (string $kind, array $changes, Closure $check) {
    // Synthetic: Q2333719 (on CatalogueFetcher::QUARANTINED) is not recorded; it is answered here as a copy of a
    // recorded club or stadium under the vandalised label, and a recorded item is given a statement pointing at it.
    fakeCatalogueWikidata($changes);

    $output = runCatalogueFetch();

    expect($output)->toContain("Skipped {$kind} Q2333719: quarantined (".CatalogueFetcher::QUARANTINED['Q2333719'].')');
    foreach (SNAPSHOT_FILES as $file) {
        expect(fetchedRows($file))->not->toHaveKey('Q2333719');
    }
    foreach (fetchedFiles($this->out) as $content) {
        expect($content)->not->toContain('Q2333719')->not->toContain('Gordo pancho');
    }
    $check();
    expect(CatalogueSnapshot::load($this->out)->errors())->toBe([]);
})->with([
    'club' => [
        'club',
        [
            'Q2333719' => fn (array $none, array $recorded) => [
                ...$recorded['Q170703'],
                'id' => 'Q2333719',
                'labels' => ['en' => ['language' => 'en', 'value' => 'Club Atlético Gordo pancho Agusneta']],
            ],
            'Q10599' => function (array $person) {
                $person['claims']['P54'][] = [
                    'mainsnak' => ['snaktype' => 'value', 'property' => 'P54', 'datavalue' => ['value' => ['id' => 'Q2333719'], 'type' => 'wikibase-entityid']],
                    'rank' => 'normal',
                ];

                return $person;
            },
        ],
        // Sean Dyche keeps his recorded spells.
        fn () => expect(collect(fetchedRow('people', 'Q10599')['spells'])->pluck('club')->all())
            ->toBe(['Q19490', 'Q48935', 'Q19456', 'Q18520', 'Q19487', 'Q2714', 'Q48945']),
    ],
    'stadium' => [
        'stadium',
        [
            'Q2333719' => fn (array $none, array $recorded) => [
                ...$recorded['Q159848'],
                'id' => 'Q2333719',
                'labels' => ['en' => ['language' => 'en', 'value' => 'Club Atlético Gordo pancho Agusneta']],
            ],
            'Q7156' => function (array $club) {
                $club['claims']['P115'][] = [
                    'mainsnak' => ['snaktype' => 'value', 'property' => 'P115', 'datavalue' => ['value' => ['id' => 'Q2333719'], 'type' => 'wikibase-entityid']],
                    'rank' => 'normal',
                ];

                return $club;
            },
        ],
        // FC Barcelona keeps its ten recorded home venue statements.
        fn () => expect(fetchedRow('clubs', 'Q7156')['stadiums'])->toHaveCount(10),
    ],
]);

it('keeps a reviewed item, property, value and reason per wrong statement', function () {
    expect(CatalogueFetcher::WRONG_STATEMENTS)->not->toBeEmpty();
    foreach (CatalogueFetcher::WRONG_STATEMENTS as $qid => $properties) {
        expect($qid)->toMatch('/^Q[1-9]\d*$/')->and($properties)->not->toBeEmpty();
        foreach ($properties as $property => $values) {
            expect($property)->toBeIn([CatalogueFetcher::LOCATED_IN, CatalogueFetcher::HEADQUARTERS])->and($values)->not->toBeEmpty();
            foreach ($values as $value => $reason) {
                expect($value)->toMatch('/^Q[1-9]\d*$/')->and($reason)->toBeString()->not->toBe('');
            }
        }
    }
});

it('leaves out a statement on WRONG_STATEMENTS, and reports it and one Wikidata no longer holds', function (array $changes, string $nation, ?string $city, string $line) {
    // Hill Dickinson Stadium (Q29347805, Everton's ground in Liverpool, England; recorded) as a pack stadium, with
    // Australia (Q408) as a pack nation. Its P131 is City of Liverpool (Q1309863), the local government area in New
    // South Wales, Australia. Synthetic: Australia given its own P3441 AUS, so the P131 walk could stop there.
    File::ensureDirectoryExists($this->packDir);
    $pack = json_decode(File::get(FETCH_FIXTURES.'/pack/entities.json'), true, flags: JSON_THROW_ON_ERROR);
    $pack[] = ['qid' => 'Q29347805', 'kind' => 'stadium', 'name' => 'Hill Dickinson Stadium', 'aliases' => []];
    $pack[] = ['qid' => 'Q408', 'kind' => 'nation', 'name' => 'Australia', 'aliases' => []];
    File::put("{$this->packDir}/entities.json", json_encode($pack, JSON_THROW_ON_ERROR));
    config(['content.path' => $this->packDir]);
    fakeCatalogueWikidata([
        'Q408' => function (array $nation) {
            $nation['claims']['P3441'] = [fifaCodeStatement('AUS')];

            return $nation;
        },
        ...$changes,
    ]);

    $output = runCatalogueFetch();

    // Without its P131 the stadium has no place to walk from and takes its P17, the United Kingdom.
    expect(fetchedRow('stadiums', 'Q29347805'))->toMatchArray(['nation' => $nation, 'city' => $city])
        ->and($output)->toContain($line);
    expect(CatalogueSnapshot::load($this->out)->errors())->toBe([]);
})->with([
    'the wrong P131 on Wikidata' => [
        [],
        'Q145',
        null,
        'Skipped statement P131 Q1309863 of Q29347805: on CatalogueFetcher::WRONG_STATEMENTS ('.CatalogueFetcher::WRONG_STATEMENTS['Q29347805']['P131']['Q1309863'].'), left out',
    ],
    'the statement gone from Wikidata (synthetic: P131 New South Wales instead)' => [
        ['Q29347805' => function (array $stadium) {
            $stadium['claims']['P131'] = [itemStatement('P131', 'Q3224')];

            return $stadium;
        }],
        'Q408',
        'New South Wales',
        'Skipped statement P131 Q1309863 of Q29347805: on CatalogueFetcher::WRONG_STATEMENTS but no longer on Wikidata, take it off the list',
    ],
]);

it('skips a label whose TextNormalizer::norm() is longer than entity_aliases.alias_norm, a pack entity keeps its pack name', function (string $qid, Closure $check) {
    // Synthetic: 143 characters, 161 after norm() ("ß" becomes "ss"), so the name alias would not fit alias_norm.
    $label = mb_trim(str_repeat('Fußball ', 18));
    expect(mb_strlen($label))->toBeLessThanOrEqual(150)
        ->and(mb_strlen(TextNormalizer::norm($label)))->toBeGreaterThan(CatalogueSnapshot::NAME_NORM_MAX);
    fakeCatalogueWikidata([$qid => function (array $club) use ($label) {
        $club['labels'] = ['en' => ['language' => 'en', 'value' => $label]];

        return $club;
    }]);

    $output = runCatalogueFetch();

    $check($output);
    foreach (fetchedFiles($this->out) as $content) {
        expect($content)->not->toContain('Fußball');
    }
    expect(CatalogueSnapshot::load($this->out)->errors())->toBe([]);
})->with([
    'Nottingham Forest' => ['Q19490', function (string $output) {
        expect($output)->toContain('Skipped club Q19490: English label longer than '.CatalogueSnapshot::NAME_NORM_MAX.' characters after TextNormalizer::norm()')
            ->and(fetchedRows('clubs'))->not->toHaveKey('Q19490')
            ->and(collect(fetchedRow('people', 'Q10599')['spells'])->pluck('club')->all())->not->toContain('Q19490');
    }],
    'FC Barcelona, a pack club' => ['Q7156', function (string $output) {
        expect($output)->not->toContain('Skipped club Q7156')
            ->and(fetchedRow('clubs', 'Q7156')['name'])->toBe('Barcelona');
    }],
]);

it('skips a label with no letter or digit left after TextNormalizer::norm(), a pack entity keeps its pack name', function (string $qid, Closure $check) {
    // Synthetic: a label of punctuation only, whose name alias would have an empty alias_norm.
    expect(TextNormalizer::norm('?!'))->toBe('');
    fakeCatalogueWikidata([$qid => function (array $club) {
        $club['labels'] = ['en' => ['language' => 'en', 'value' => '?!']];

        return $club;
    }]);

    $output = runCatalogueFetch();

    $check($output);
    foreach (fetchedFiles($this->out) as $content) {
        expect($content)->not->toContain('"?!"');
    }
    expect(CatalogueSnapshot::load($this->out)->errors())->toBe([]);
})->with([
    'Nottingham Forest' => ['Q19490', function (string $output) {
        expect($output)->toContain('Skipped club Q19490: English label with no letter or digit left after TextNormalizer::norm()')
            ->and(fetchedRows('clubs'))->not->toHaveKey('Q19490')
            ->and(collect(fetchedRow('people', 'Q10599')['spells'])->pluck('club')->all())->not->toContain('Q19490');
    }],
    'FC Barcelona, a pack club' => ['Q7156', function (string $output) {
        expect($output)->not->toContain('Skipped club Q7156')
            ->and(fetchedRow('clubs', 'Q7156')['name'])->toBe('Barcelona');
    }],
]);

it('writes nothing and fails when the snapshot cannot be encoded as JSON', function () {
    // Synthetic: Nottingham Forest's label as bytes that are not UTF-8, which no Wikidata answer can carry (every
    // answer is decoded from JSON); json_encode() in SnapshotWriter::encode() throws a JsonException on them.
    fakeCatalogueWikidata();
    $this->app->instance(WikidataClient::class, new class extends WikidataClient
    {
        public function entities(array $qids): array
        {
            $entities = parent::entities($qids);
            if (isset($entities['Q19490'])) {
                $entities['Q19490']['labels']['en']['value'] = "Nottingham \xB1 Forest";
            }

            return $entities;
        }
    });

    $this->artisan('catalogue:fetch', ['--path' => $this->out])
        ->expectsOutputToContain('Nothing written: Malformed UTF-8 characters')
        ->assertFailed();

    expect(File::exists($this->out))->toBeFalse();
});

it('falls back to the best P17 that is kept when the nation the P131 chain reaches is left out', function (array $p17, string $nation) {
    // Synthetic: Wales (Q25) without its English label is left out of the nations. Cardiff City and its stadium reach
    // Wales through Cardiff (Q10690); their P17 is the United Kingdom (Q145, also Sean Dyche's P27), or Argentina
    // (Q414), a nation nothing else in the recordings reaches.
    fakeCatalogueWikidata([
        'Q25' => function (array $wales) {
            $wales['labels'] = [];

            return $wales;
        },
        'Q18662' => function (array $club) use ($p17) {
            $club['claims']['P17'] = $p17;

            return $club;
        },
        'Q867902' => function (array $stadium) use ($p17) {
            $stadium['claims']['P17'] = $p17;

            return $stadium;
        },
    ]);

    $output = runCatalogueFetch();

    expect($output)->toContain('Skipped nation Q25: no English label')
        ->toContain("Skipped nation Q25 of Q18662: not in the nations, P17 {$nation} taken")
        ->toContain("Skipped nation Q25 of Q867902: not in the nations, P17 {$nation} taken");
    expect(fetchedRow('clubs', 'Q18662')['nation'])->toBe($nation)
        ->and(fetchedRow('stadiums', 'Q867902')['nation'])->toBe($nation)
        ->and(fetchedRows('nations'))->toHaveKey($nation)->not->toHaveKey('Q25')
        // A person has no P17 fallback.
        ->and(fetchedRow('people', 'Q184586')['nation'])->toBeNull();
    expect(CatalogueSnapshot::load($this->out)->errors())->toBe([]);
})->with([
    'United Kingdom, already a nation' => [
        [['mainsnak' => ['snaktype' => 'value', 'property' => 'P17', 'datavalue' => ['value' => ['id' => 'Q145'], 'type' => 'wikibase-entityid']], 'rank' => 'normal']],
        'Q145',
    ],
    // Wales first, but deprecated: not a best statement.
    'Argentina, added for the fallback' => [
        [
            ['mainsnak' => ['snaktype' => 'value', 'property' => 'P17', 'datavalue' => ['value' => ['id' => 'Q25'], 'type' => 'wikibase-entityid']], 'rank' => 'deprecated'],
            ['mainsnak' => ['snaktype' => 'value', 'property' => 'P17', 'datavalue' => ['value' => ['id' => 'Q414'], 'type' => 'wikibase-entityid']], 'rank' => 'normal'],
        ],
        'Q414',
    ],
]);

it('restores the previous snapshot when a rename fails part way', function () {
    // people.jsonl, renamed last, is a directory: renaming the new file onto it fails after the other three were
    // swapped in.
    File::ensureDirectoryExists("{$this->out}/people.jsonl");
    foreach (['nations', 'stadiums', 'clubs'] as $kind) {
        File::put("{$this->out}/{$kind}.jsonl", "old\n");
    }
    $rows = ['nations' => [['qid' => 'Q21', 'name' => 'England', 'fifa_code' => 'ENG']]];

    expect(fn () => (new SnapshotWriter)->write($this->out, $rows))
        ->toThrow(RuntimeException::class, 'people.jsonl');

    expect(fetchedFiles($this->out))->toBe(['clubs.jsonl' => "old\n", 'nations.jsonl' => "old\n", 'stadiums.jsonl' => "old\n"])
        ->and(File::isDirectory("{$this->out}/people.jsonl"))->toBeTrue()
        ->and(File::directories($this->out))->toBe(["{$this->out}/people.jsonl"]);
});

it('records no backup it could not make, so the restore puts back only the files it moved aside', function () {
    // The backup name of stadiums.jsonl is taken by a non-empty directory: renaming the old file onto it fails after
    // nations.jsonl was moved aside.
    File::ensureDirectoryExists($this->out);
    foreach (SNAPSHOT_FILES as $kind) {
        File::put("{$this->out}/{$kind}.jsonl", "old {$kind}\n");
    }
    File::ensureDirectoryExists("{$this->out}/stadiums.jsonl.tmp-test.old/blocked");
    $rows = ['nations' => [['qid' => 'Q21', 'name' => 'England', 'fifa_code' => 'ENG', 'confederation' => 'UEFA']]];

    $error = null;
    try {
        (new SnapshotWriter('.tmp-test'))->write($this->out, $rows);
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }

    expect($error)->toStartWith("Could not rename {$this->out}/stadiums.jsonl to {$this->out}/stadiums.jsonl.tmp-test.old: ")
        ->toEndWith('; the previous snapshot is back in place')
        ->not->toContain('could not be put back');
    expect(fetchedFiles($this->out))->toBe([
        'clubs.jsonl' => "old clubs\n", 'nations.jsonl' => "old nations\n", 'people.jsonl' => "old people\n", 'stadiums.jsonl' => "old stadiums\n",
    ])
        ->and(File::directories($this->out))->toBe(["{$this->out}/stadiums.jsonl.tmp-test.old"])
        ->and(File::isDirectory("{$this->out}/stadiums.jsonl.tmp-test.old/blocked"))->toBeTrue();
});

it('writes under a random temporary suffix by default', function () {
    $rows = ['nations' => [['qid' => 'Q21', 'name' => 'England', 'fifa_code' => 'ENG', 'confederation' => 'UEFA']]];

    (new SnapshotWriter)->write($this->out, $rows);

    expect(array_keys(fetchedFiles($this->out)))->toBe(['clubs.jsonl', 'nations.jsonl', 'people.jsonl', 'stadiums.jsonl'])
        ->and(File::get("{$this->out}/nations.jsonl"))->toBe('{"qid":"Q21","name":"England","fifa_code":"ENG","confederation":"UEFA"}'."\n");
});

it('prints one line, writes nothing and fails when Wikidata answers HTTP 500', function () {
    // A 500 is not retried; the RequestException message spans several lines (status line, then the body).
    Http::fake(['*.wikidata.org/*' => Http::response("Internal Server Error\n\nTry again later", 500)]);

    $exit = Artisan::call('catalogue:fetch', ['--path' => $this->out]);

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toBe("Nothing written: HTTP request returned status code 500: Internal Server Error Try again later\n")
        ->and(File::exists($this->out))->toBeFalse();
});

it('leaves the old snapshot in place when the fetch fails', function () {
    File::ensureDirectoryExists($this->out);
    foreach (SNAPSHOT_FILES as $kind) {
        File::put("{$this->out}/{$kind}.jsonl", "old\n");
    }
    Http::fake(['query.wikidata.org/*' => Http::response('', 500)]);

    $this->artisan('catalogue:fetch', ['--path' => $this->out])->assertFailed();

    expect(fetchedFiles($this->out))->toBe(['clubs.jsonl' => "old\n", 'nations.jsonl' => "old\n", 'people.jsonl' => "old\n", 'stadiums.jsonl' => "old\n"]);
});
