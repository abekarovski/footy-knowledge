<?php

use App\Catalogue\CatalogueSnapshot;
use App\Catalogue\Fetch\CatalogueFetcher;
use App\Catalogue\Fetch\Competitions;
use App\Catalogue\Fetch\SitelinkCounts;
use App\Catalogue\Fetch\SnapshotWriter;
use App\Catalogue\Fetch\TeamClassifier;
use App\Content\Drafting\WikidataItems;
use App\Content\Wikidata\WikidataClient;
use App\Enums\Confederation;
use App\Enums\FactSource;
use App\Support\TextNormalizer;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

require_once __DIR__.'/GithubFetchSupport.php';

/*
 * catalogue:fetch against the recorded Wikidata answers in tests/Fixtures/catalogue/wikidata (what they hold and when
 * they were recorded: its README.md). The fake answers every wbgetentities id from entities.json, every people
 * query with the rows of sparql-people.json inside its sitelink range, every national-team lookup query with the
 * rows of sparql-national-teams.json for the nations it asks for, and every edition and members query with the
 * answer sparql-queries.json holds for exactly that query text; an id or query it has no recording for is answered
 * as missing (no rows) and listed in $this->unrecorded, which every run expects to stay empty. A sitelinks query
 * (SitelinkCounts::query()) is not recorded: every QID it asks for gets 40, or what fakeCatalogueWikidata() is told.
 */

const FETCH_FIXTURES = __DIR__.'/../../Fixtures/catalogue/wikidata';

const SNAPSHOT_FILES = ['nations', 'stadiums', 'clubs', 'people', 'national_teams', 'competitions', 'editions', 'team_names', 'names'];

/** The files of the pre-#24 snapshot, the ones the writer failure tests put in the way. */
const FOUR_FILES = ['nations', 'stadiums', 'clubs', 'people'];

const SNAPSHOT_KEYS = SnapshotWriter::KEYS;

beforeEach(function () {
    $this->out = storage_path('framework/testing/catalogue-fetch-'.Str::random(10));
    $this->cacheDir = storage_path('framework/testing/catalogue-fetch-cache-'.Str::random(10));
    $this->packDir = storage_path('framework/testing/catalogue-fetch-pack-'.Str::random(10));
    $this->runs = storage_path('framework/testing/catalogue-fetch-runs-'.Str::random(10));
    $this->unrecorded = new ArrayObject;
    $this->defaultRuns = (string) config('catalogue.runs_path');
    config([
        'catalogue.runs_path' => $this->runs,
        'content.path' => FETCH_FIXTURES.'/pack',
        'content.cache_path' => $this->cacheDir,
        'content.contact_email' => '',
    ]);
    // The recordings are of 2026-12-01 and every `retrieved` the tests compare is that day.
    Carbon::setTestNow('2026-12-01 10:00:00');
});

afterEach(function () {
    File::deleteDirectory($this->out);
    File::deleteDirectory($this->cacheDir);
    File::deleteDirectory($this->packDir);
    File::deleteDirectory($this->runs);
    Carbon::setTestNow();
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
 * @param  array<string, list<string>>  $queryRows  QIDs to answer a recorded query with instead of its recorded rows, by the query's text
 * @param  array<string, bool>  $countryClasses  whether the nation query (CountryClasses::query()) finds a QID under a root class, instead of the recording: every asked QID that sparql-country-classes.json asked and Wikidata did not answer is no country, every other is one
 * @param  array<string, int|null>  $sitelinks  the count a sitelinks query answers for a QID instead of 40; null leaves the QID out of the answer
 */
function fakeCatalogueWikidata(array $changes = [], ?array $sparqlRows = null, array $queryRows = [], array $countryClasses = [], array $sitelinks = []): void
{
    $entities = fetchFixtureEntities();
    $recordedEntities = $entities;
    foreach ($changes as $qid => $change) {
        $entities[$qid] = $change($entities[$qid] ?? [], $recordedEntities);
    }
    $recorded = json_decode(File::get(FETCH_FIXTURES.'/sparql-people.json'), true, flags: JSON_THROW_ON_ERROR);
    $nationalTeams = json_decode(File::get(FETCH_FIXTURES.'/sparql-national-teams.json'), true, flags: JSON_THROW_ON_ERROR);
    $queries = json_decode(File::get(FETCH_FIXTURES.'/sparql-queries.json'), true, flags: JSON_THROW_ON_ERROR);
    // A recorded nation that Wikidata's answer to CountryClasses::query() lacks is no country; every other QID is.
    $recordedClasses = json_decode(File::get(FETCH_FIXTURES.'/sparql-country-classes.json'), true, flags: JSON_THROW_ON_ERROR);
    $others = array_fill_keys(array_diff($recordedClasses['asked'], WikidataItems::qids($recordedClasses['results']['bindings'], 'item')), true);
    foreach ($countryClasses as $qid => $country) {
        $others[$qid] = ! $country;
    }
    $unrecorded = test()->unrecorded;

    foreach ($queryRows as $query => $qids) {
        $queries[$query] = array_map(fn (string $qid) => ['team' => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/'.$qid]], $qids);
    }

    Http::fake(function (Request $request) use ($entities, $recorded, $nationalTeams, $queries, $sparqlRows, $unrecorded, $others, $sitelinks) {
        $url = $request->url();
        if (str_starts_with($url, 'https://query.wikidata.org/sparql?') && str_starts_with((string) $request['query'], '#footy:sitelinks')) {
            $rows = [];
            foreach (sitelinksAsked((string) $request['query']) as $qid) {
                $count = array_key_exists($qid, $sitelinks) ? $sitelinks[$qid] : 40;
                if ($count !== null) {
                    $rows[] = ['item' => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/'.$qid], 'sitelinks' => ['type' => 'literal', 'value' => (string) $count]];
                }
            }

            return Http::response(['head' => ['vars' => ['item', 'sitelinks']], 'results' => ['bindings' => $rows]]);
        }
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
        if (str_starts_with($url, 'https://query.wikidata.org/sparql?') && str_contains((string) $request['query'], 'VALUES ?item { wd:') && str_contains((string) $request['query'], 'wdt:P31/wdt:P279*')) {
            preg_match('/VALUES \?item \{([^}]*)\}/', (string) $request['query'], $values);
            $asked = array_map(fn (string $v) => mb_substr($v, 3), preg_split('/\s+/', mb_trim($values[1])));

            return Http::response(['head' => ['vars' => ['item']], 'results' => ['bindings' => array_values(array_map(
                fn (string $qid) => ['item' => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/'.$qid]],
                array_filter($asked, fn (string $qid) => ! ($others[$qid] ?? false)),
            ))]]);
        }
        if (str_starts_with($url, 'https://query.wikidata.org/sparql?') && str_contains((string) $request['query'], 'VALUES ?nation')) {
            preg_match('/VALUES \?nation \{([^}]*)\}/', (string) $request['query'], $values);
            $asked = array_fill_keys(array_map(fn (string $v) => 'http://www.wikidata.org/entity/'.mb_substr($v, 3), preg_split('/\s+/', mb_trim($values[1]))), true);

            return Http::response(['head' => ['vars' => ['nation', 'team']], 'results' => ['bindings' => array_values(array_filter(
                $nationalTeams['results']['bindings'],
                fn (array $row) => isset($asked[$row['nation']['value']]),
            ))]]);
        }
        if (str_starts_with($url, 'https://query.wikidata.org/sparql?') && ! str_contains((string) $request['query'], '?sitelinks')) {
            $query = (string) $request['query'];
            if (! isset($queries[$query])) {
                $unrecorded[] = 'query: '.$query;
            }

            return Http::response(['head' => ['vars' => []], 'results' => ['bindings' => $queries[$query] ?? []]]);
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

/** @return list<string> the QIDs a sitelinks query asks for */
function sitelinksAsked(string $query): array
{
    preg_match('/VALUES \?item \{([^}]*)\}/', $query, $values);

    return array_map(fn (string $value) => mb_substr($value, 3), preg_split('/\s+/', mb_trim($values[1])));
}

/** @return list<string> the sitelinks queries sent, in order */
function sitelinksQueries(): array
{
    return collect(catalogueFetchRequests())
        ->filter(fn (Request $r) => str_starts_with($r->url(), 'https://query.wikidata.org/sparql?') && str_starts_with((string) $r['query'], '#footy:sitelinks'))
        ->map(fn (Request $r) => (string) $r['query'])->values()->all();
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
            // team_names.jsonl has no qid and several rows a team: the last one stays.
            $rows[$row['qid'] ?? $row['team']] = $row;
        }
    }

    return $rows;
}

/** @return array<string, mixed> */
function fetchedRow(string $kind, string $qid): array
{
    return fetchedRows($kind)[$qid] ?? throw new RuntimeException("{$qid} is not in {$kind}.jsonl");
}

/**
 * A person's spells as the tests before #24 read them: `club` for `team`, and only team, start, end and loan.
 *
 * @return list<array{club: string, start: string|null, end: string|null, loan: bool}>
 */
function spellsOf(string $qid): array
{
    return array_map(fn (array $spell) => [
        'club' => $spell['team'], 'start' => $spell['start'], 'end' => $spell['end'], 'loan' => $spell['loan'],
    ], fetchedRow('people', $qid)['spells']);
}

/**
 * What a clean snapshot is, checked here without CatalogueSnapshot::load(): every line has exactly the keys of its file
 * in order, every reference points at a QID of the file it names, every name fits entity_aliases.alias_norm, and
 * every date is a date Season and the writer accept.
 */
function expectCleanSnapshot(): void
{
    $rows = [];
    foreach (SNAPSHOT_FILES as $kind) {
        $rows[$kind] = array_values(fetchedRows($kind));
        foreach (File::lines(test()->out."/{$kind}.jsonl") as $line) {
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            expect(array_keys($row))->toBe(SnapshotWriter::KEYS[$kind], "{$kind}: {$line}");
            if (isset($row['name'])) {
                expect(mb_strlen(TextNormalizer::norm($row['name'])))->toBeGreaterThan(0)
                    ->toBeLessThanOrEqual(CatalogueSnapshot::NAME_NORM_MAX);
            }
        }
    }
    $has = fn (string $kind, ?string $qid): bool => $qid === null || isset(fetchedRows($kind)[$qid]);
    $teams = [...fetchedRows('clubs'), ...fetchedRows('national_teams')];
    foreach (['people', 'clubs', 'stadiums', 'national_teams', 'competitions'] as $kind) {
        foreach ($rows[$kind] as $row) {
            expect($has('nations', $row['nation']))->toBeTrue("{$kind} {$row['qid']}: nation {$row['nation']}");
        }
    }
    foreach ($rows['people'] as $person) {
        foreach ($person['spells'] as $spell) {
            expect($teams)->toHaveKey($spell['team']);
        }
    }
    foreach ($rows['clubs'] as $club) {
        foreach ($club['stadiums'] as $home) {
            expect($has('stadiums', $home['stadium']))->toBeTrue();
        }
    }
    foreach ($rows['editions'] as $edition) {
        expect($has('competitions', $edition['competition']))->toBeTrue()
            ->and($edition['season'])->toMatch('/^\d{4}(-\d{2})?$/');
        foreach ([...$edition['teams'], ...($edition['winner'] === null ? [] : [$edition['winner']])] as $entry) {
            expect($teams)->toHaveKey($entry['team']);
        }
    }
    foreach ($rows['team_names'] as $name) {
        expect($teams)->toHaveKey($name['team']);
    }
    foreach ($rows['names'] as $names) {
        expect($names['names'])->not->toBe([])
            ->and(isset(fetchedRows('people')[$names['qid']]) || isset(fetchedRows('national_teams')[$names['qid']]) || isset(fetchedRows('clubs')[$names['qid']]))->toBeTrue();
    }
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

it('writes the nine Wikidata files sorted, with every key in the fixed order', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    expect(array_keys(fetchedFiles($this->out)))->toBe(['clubs.jsonl', 'competitions.jsonl', 'editions.jsonl', 'names.jsonl', 'national_teams.jsonl', 'nations.jsonl', 'people.jsonl', 'stadiums.jsonl', 'team_names.jsonl']);
    $seen = [];
    foreach (SNAPSHOT_FILES as $kind) {
        $content = File::get("{$this->out}/{$kind}.jsonl");
        expect($content)->not->toBe('')->toEndWith("\n");
        $numbers = [];
        foreach (explode("\n", mb_rtrim($content, "\n")) as $line) {
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            expect(array_keys($row))->toBe(SNAPSHOT_KEYS[$kind])
                ->and($line)->toBe(json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            if (isset($row['name'])) {
                expect($row['name'])->toBeString()->not->toBe('')
                    ->and(mb_strlen($row['name']))->toBeLessThanOrEqual(150);
            }
            if ($kind === 'names' || $kind === 'editions') {
                // names.jsonl holds the QIDs of people, national teams and clubs, editions.jsonl its own.
                $numbers[] = (int) mb_substr($row['qid'], 1);

                continue;
            }
            if ($kind === 'team_names') {
                $numbers[] = (int) mb_substr($row['team'], 1);

                continue;
            }
            expect($seen)->not->toHaveKey($row['qid']);
            $seen[$row['qid']] = $kind;
            $numbers[] = (int) mb_substr($row['qid'], 1);
        }
        $sorted = $numbers;
        sort($sorted);
        if ($kind !== 'team_names') {
            expect($numbers)->toBe($sorted);
        }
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
    $teams = [...$clubs, ...fetchedRows('national_teams')];
    foreach (fetchedRows('people') as $person) {
        expect($person['nation'] === null || isset($nations[$person['nation']]))->toBeTrue();
        foreach ($person['spells'] as $spell) {
            expect(array_keys($spell))->toBe(SnapshotWriter::SPELL_KEYS)
                ->and($teams)->toHaveKey($spell['team'])
                ->and($spell['retrieved'])->toMatch('/^\d{4}-\d{2}-\d{2}$/');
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
    $editions = [];
    $members = [];
    $fifaTeams = [];
    $classes = [];
    foreach (catalogueFetchRequests() as $request) {
        if (str_starts_with($request->url(), 'https://query.wikidata.org/sparql?')) {
            $query = (string) $request['query'];
            match (true) {
                str_starts_with($query, '#footy:sitelinks') => null,
                str_contains($query, 'wdt:P31/wdt:P279*') => $classes[] = $query,
                str_contains($query, 'wdt:P106') => $sparql[] = $query,
                $query === CatalogueFetcher::fifaNationalTeamsQuery() => $fifaTeams[] = $query,
                str_contains($query, 'VALUES ?nation') => $lookups[] = $query,
                str_contains($query, 'wdt:P3450') => $editions[] = $query,
                default => $members[] = $query,
            };

            continue;
        }
        expect($request->url())->toStartWith('https://www.wikidata.org/w/api.php?')
            ->and($request['action'])->toBe('wbgetentities')
            ->and(count(explode('|', (string) $request['ids'])))->toBeLessThanOrEqual(50);
    }
    // One query for the national teams that carry a FIFA code.
    expect($fifaTeams)->toHaveCount(1);
    // One query for the code-less nations' classes (at most LOOKUP_BATCH of them each).
    expect($classes)->toHaveCount(1);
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
    // One editions query per competition, in the order of Competitions::ALL; one members query per team, each once.
    expect($editions)->toBe(array_map(CatalogueFetcher::editionsQuery(...), Competitions::qids()))
        ->and($members)->not->toBeEmpty()
        ->and($members)->toBe(array_values(array_unique($members)));
    foreach ($members as $query) {
        expect(preg_match('/^SELECT DISTINCT \?person WHERE \{ \?person p:P54 \?statement \. \?statement ps:P54 wd:(Q\d+) ;/', $query, $m))->toBe(1)
            ->and($query)->toBe(CatalogueFetcher::membersQuery($m[1]));
    }
    expect(array_key_exists('Q10599', fetchedRows('people')))->toBe($withDyche);
})->with([
    'default threshold 30' => [[], ['FILTER(?sitelinks >= 30 && ?sitelinks < 40)', 'FILTER(?sitelinks >= 40 && ?sitelinks < 60)', 'FILTER(?sitelinks >= 60)'], true],
    '--min-sitelinks=40' => [['--min-sitelinks' => '40'], ['FILTER(?sitelinks >= 40 && ?sitelinks < 50)', 'FILTER(?sitelinks >= 50 && ?sitelinks < 70)', 'FILTER(?sitelinks >= 70)'], false],
]);

it('keeps clubs and senior national teams, never youth, reserve or Olympic teams, and no spell to them', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    $clubs = fetchedRows('clubs');
    expect($clubs)->toHaveKeys(['Q7156', 'Q8682', 'Q18656', 'Q75729', 'Q1543', 'Q522899', 'Q3558590', 'Q65070115'])
        ->not->toHaveKey('Q267245')->not->toHaveKey('Q7579547')->not->toHaveKey('Q47762')
        ->not->toHaveKey('Q204238')->not->toHaveKey('Q3590758')->not->toHaveKey('Q23848735')
        ->not->toHaveKey('Q1387375');
    // The senior national teams are national_teams, with the gender their P2094 gives; youth and Olympic ones are not.
    $nationalTeams = fetchedRows('national_teams');
    expect($nationalTeams)->toHaveKeys(['Q267245', 'Q47762'])
        ->not->toHaveKey('Q204238')->not->toHaveKey('Q922698')->not->toHaveKey('Q899189')->not->toHaveKey('Q7579547')
        ->and($nationalTeams['Q267245'])->toBe(['qid' => 'Q267245', 'name' => 'Portugal men\'s national football team', 'nation' => 'Q45', 'gender' => 'men', 'sitelinks' => 40]);

    expect(spellsOf('Q11571'))->toBe([
        ['club' => 'Q3434146', 'start' => '1992', 'end' => '1995', 'loan' => false],
        ['club' => 'Q216459', 'start' => '1995', 'end' => '1997', 'loan' => false],
        ['club' => 'Q75729', 'start' => '2002', 'end' => '2003', 'loan' => false],
        ['club' => 'Q18656', 'start' => '2003', 'end' => '2009', 'loan' => false],
        ['club' => 'Q267245', 'start' => '2003', 'end' => '2026', 'loan' => false],
        ['club' => 'Q8682', 'start' => '2009', 'end' => '2018', 'loan' => false],
        ['club' => 'Q1422', 'start' => '2018', 'end' => '2021-08-26', 'loan' => false],
        ['club' => 'Q18656', 'start' => '2021-08-27', 'end' => '2022-11-22', 'loan' => false],
        ['club' => 'Q482764', 'start' => '2023-01', 'end' => null, 'loan' => false],
    ]);
    // Women's clubs count as clubs, and women's senior national teams (Spain, Catalonia) as national teams.
    expect(collect(spellsOf('Q4721366'))->pluck('club')->unique()->sort()->values()->all())
        ->toBe(['Q20977930', 'Q3558590', 'Q5010402', 'Q522899', 'Q592748', 'Q65070115', 'Q847623']);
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

/** A synthetic nation item: the English label and, when given, an own FIFA code. */
function syntheticNation(string $qid, string $label, ?string $code = null): Closure
{
    return fn () => [
        'type' => 'item', 'id' => $qid, 'lastrevid' => 1,
        'labels' => ['en' => ['language' => 'en', 'value' => $label]],
        'claims' => $code === null ? [] : ['P3441' => [[
            'mainsnak' => ['snaktype' => 'value', 'property' => 'P3441', 'datavalue' => ['value' => $code, 'type' => 'string']],
            'rank' => 'normal', 'id' => "{$qid}\$F",
        ]]],
    ];
}

/** Sean Dyche (Q10599, one P27, no P1532) given $nation as his one P27. */
function citizenOf(string $nation): Closure
{
    return function (array $person) use ($nation) {
        $person['claims']['P27'] = [itemStatement('P27', $nation)];

        return $person;
    };
}

/** @return list<list<string>> the nations each nation class query (CountryClasses::query()) asked, in order */
function countryClassQueries(): array
{
    $asked = [];
    foreach (catalogueFetchRequests() as $request) {
        if (str_starts_with($request->url(), 'https://query.wikidata.org/sparql?') && str_contains((string) $request['query'], 'wdt:P31/wdt:P279*')) {
            preg_match('/VALUES \?item \{ ([^}]*) \}/', (string) $request['query'], $values);
            $asked[] = array_map(fn (string $v) => mb_substr($v, 3), explode(' ', $values[1]));
        }
    }

    return $asked;
}

it('leaves a nation with no FIFA code out when its P31 is under no country, state or territory class, and gives a person whose only nation it is none', function () {
    // Synthetic: Sean Dyche's one P27 is "chili pepper" (Q165199, as Q2741350's P27 on Wikidata).
    fakeCatalogueWikidata([
        'Q165199' => syntheticNation('Q165199', 'chili pepper'),
        'Q10599' => citizenOf('Q165199'),
    ], countryClasses: ['Q165199' => false]);

    $output = runCatalogueFetch();

    expect(fetchedRows('nations'))->not->toHaveKey('Q165199')->toHaveKey('Q21')
        ->and(fetchedRow('people', 'Q10599')['nation'])->toBeNull()
        ->and($output)->toContain('Skipped nation Q165199 (chili pepper): no FIFA code and its P31 is under none of the classes country, sovereign state, historical country, state, dependent territory, left out')
        ->toContain('Skipped nation Q165199 of Q10599: not in the nations, left out');
    // The names of a left-out nation are no names of the snapshot either.
    expect(File::get("{$this->out}/names.jsonl"))->not->toContain('chili pepper');
    expectCleanSnapshot();
});

it('asks for the classes of the nations with no FIFA code only, once, and never for a pack nation', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    $queries = countryClassQueries();
    expect($queries)->toHaveCount(1);
    $asked = $queries[0];
    $nations = fetchedRows('nations');
    // Q145 (United Kingdom) has no code of its own or its teams'; Q20 (Norway, pack) has one but would not be asked anyway.
    expect($asked)->toContain('Q145')
        ->and($asked)->not->toContain('Q21')->not->toContain('Q20')->not->toContain('Q25')
        ->and($asked)->toBe(array_values(array_unique($asked)));
    foreach ($asked as $qid) {
        expect($nations[$qid]['fifa_code'] ?? null)->toBeNull();
    }
});

it('keeps a nation with a FIFA code of its own whatever its class (Catalonia, Åland)', function () {
    // Synthetic: Dyche's one P27 is a region with a code, whose P31 is under no root class.
    fakeCatalogueWikidata([
        'Q5705' => syntheticNation('Q5705', 'Catalonia', 'CAT'),
        'Q10599' => citizenOf('Q5705'),
    ], countryClasses: ['Q5705' => false]);

    runCatalogueFetch();

    expect(fetchedRow('nations', 'Q5705'))->toMatchArray(['name' => 'Catalonia', 'fifa_code' => 'CAT'])
        ->and(fetchedRow('people', 'Q10599')['nation'])->toBe('Q5705')
        ->and(countryClassQueries()[0])->not->toContain('Q5705');
});

it('keeps a nation with no code that is under a root class (a dependent territory, a historical country)', function () {
    fakeCatalogueWikidata([
        'Q23635' => syntheticNation('Q23635', 'Bermuda'),
        'Q10599' => citizenOf('Q23635'),
    ]);

    runCatalogueFetch();

    expect(fetchedRow('nations', 'Q23635'))->toMatchArray(['fifa_code' => null])
        ->and(fetchedRow('people', 'Q10599')['nation'])->toBe('Q23635')
        ->and(countryClassQueries()[0])->toContain('Q23635');
});

it('keeps a pack nation without asking for its class', function () {
    // Norway (Q20) is a pack nation; its class answer says it is no country, and the pack's word stands.
    fakeCatalogueWikidata([
        'Q10599' => citizenOf('Q20'),
    ], countryClasses: ['Q20' => false]);

    runCatalogueFetch();

    expect(fetchedRows('nations'))->toHaveKey('Q20')
        ->and(fetchedRow('people', 'Q10599')['nation'])->toBe('Q20')
        ->and(countryClassQueries()[0])->not->toContain('Q20');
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
    expectCleanSnapshot();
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
        ->and(collect(spellsOf('Q10520'))->where('club', 'Q1543')->values()->all())->toBe([
            ['club' => 'Q1543', 'start' => '2009-01-07', 'end' => '2009-07', 'loan' => true],
            ['club' => 'Q1543', 'start' => '2010-01', 'end' => '2010-03', 'loan' => true],
        ])
        ->and(spellsOf('Q10599'))->toBe([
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
        spellsOf('Q10599'),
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
    expectCleanSnapshot();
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
        fn () => expect(collect(spellsOf('Q10599'))->firstWhere('club', 'Q19490'))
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
        'sitelinks' => 40,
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
        'sitelinks' => 40,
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

it('drops a FIFA code two nations claim from both when both or neither have a confederation', function () {
    // England (UEFA) given Spain's code (UEFA): both nations lose it.
    fakeCatalogueWikidata(['Q21' => function (array $nation) {
        $nation['claims']['P3441'] = [[
            'mainsnak' => ['snaktype' => 'value', 'property' => 'P3441', 'datavalue' => ['value' => 'ESP', 'type' => 'string']],
            'rank' => 'normal',
        ]];

        return $nation;
    }]);

    expect(runCatalogueFetch())->toContain('FIFA code dropped: ESP: claimed by Q21, Q29, dropped from all of them');

    expect(fetchedRow('nations', 'Q29')['fifa_code'])->toBeNull()
        ->and(fetchedRow('nations', 'Q21')['fifa_code'])->toBeNull();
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
    expectCleanSnapshot();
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
    expectCleanSnapshot();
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
    // A national team is a spell only when it is a senior team (its P2094 is men's or women's association football)
    // with an English label (Q65164317 has none).
    $entity = $team(fetchFixtureEntities()[$teamQid]);
    $senior = TeamClassifier::genderOf($entity) !== null && isset($entity['labels']['en']);
    expect(in_array($teamQid, collect(spellsOf('Q10599'))->pluck('club')->all(), true))->toBe($senior)
        ->and(isset(fetchedRows('national_teams')[$teamQid]))->toBe($senior);
    expectCleanSnapshot();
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
    // Synthetic: on Wikidata Catalonia has a code (CAT) and is no country class; here it has no code and is one.
    fakeCatalogueWikidata(['Q4721366' => function (array $person) {
        $person['claims']['P1532'] = [[
            'mainsnak' => ['snaktype' => 'value', 'property' => 'P1532', 'datavalue' => ['value' => ['entity-type' => 'item', 'numeric-id' => 5705, 'id' => 'Q5705'], 'type' => 'wikibase-entityid']],
            'rank' => 'normal',
        ]];

        return $person;
    }], countryClasses: ['Q5705' => true]);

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

it('refuses every source outside the local and testing environments, before the allowlist and any request', function (string $source) {
    Http::fake();
    $this->app['env'] = 'production';

    $this->artisan('catalogue:fetch', ['--source' => $source, '--path' => $this->out])
        ->expectsOutputToContain('catalogue:fetch runs only locally')
        ->assertFailed();

    Http::assertNothingSent();
    expect(File::exists($this->out))->toBeFalse()
        ->and(File::exists($this->runs))->toBeFalse();
})->with(['wikidata', 'openfootball', 'martj42', 'football-data (not allowed either)' => 'football-data']);

it('refuses a source that is not on the allowlist, before any request', function (string $source) {
    Http::fake();

    $this->artisan('catalogue:fetch', ['--source' => $source, '--path' => $this->out])
        ->expectsOutputToContain("\"{$source}\" is not an allowed source: only wikidata, openfootball, martj42 (CC0) can be fetched.")
        ->assertFailed();

    Http::assertNothingSent();
    expect(File::exists($this->out))->toBeFalse()
        ->and(File::exists($this->runs))->toBeFalse();
})->with(['football-data', 'transfermarkt', 'fbref', 'statsbomb']);

it('reads openfootball and martj42 only from their pinned GitHub files and sends no Wikidata request', function (string $source, string $first) {
    githubFetchSetUp();
    try {
        fakeGithub();
        useOpenfootballList(openfootballList());
        useMartj42List();

        [$status, $output] = runGithubFetch($source);

        $urls = githubRequests();
        expect($status)->toBe(0, $output)
            ->and($urls)->not->toBe([])
            ->and(test()->unrecorded->getArrayCopy())->toBe([])
            ->and($urls[0])->toStartWith("https://raw.githubusercontent.com/{$first}/");
        foreach ($urls as $url) {
            expect($url)->toStartWith('https://raw.githubusercontent.com/')->and($url)->not->toContain('wikidata.org');
        }
    } finally {
        githubFetchTearDown();
    }
})->with([
    'openfootball' => ['openfootball', 'openfootball'],
    'martj42' => ['martj42', 'martj42/international_results'],
]);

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
    expectCleanSnapshot();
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
        fn () => expect(collect(spellsOf('Q10599'))->pluck('club')->all())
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
    expectCleanSnapshot();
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
        expect($content)->not->toContain($label);
    }
    expectCleanSnapshot();
})->with([
    'Nottingham Forest' => ['Q19490', function (string $output) {
        expect($output)->toContain('Skipped club Q19490: English label longer than '.CatalogueSnapshot::NAME_NORM_MAX.' characters after TextNormalizer::norm()')
            ->and(fetchedRows('clubs'))->not->toHaveKey('Q19490')
            ->and(collect(spellsOf('Q10599'))->pluck('club')->all())->not->toContain('Q19490');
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
    expectCleanSnapshot();
})->with([
    'Nottingham Forest' => ['Q19490', function (string $output) {
        expect($output)->toContain('Skipped club Q19490: English label with no letter or digit left after TextNormalizer::norm()')
            ->and(fetchedRows('clubs'))->not->toHaveKey('Q19490')
            ->and(collect(spellsOf('Q10599'))->pluck('club')->all())->not->toContain('Q19490');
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
        public function entities(array $qids, string $languages = self::DEFAULT_LANGUAGES): array
        {
            $entities = parent::entities($qids, $languages);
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
    expectCleanSnapshot();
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
    $rows = ['nations' => [['qid' => 'Q21', 'name' => 'England', 'fifa_code' => 'ENG', 'sitelinks' => 170]], 'stadiums' => [], 'clubs' => [], 'people' => []];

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
    foreach (FOUR_FILES as $kind) {
        File::put("{$this->out}/{$kind}.jsonl", "old {$kind}\n");
    }
    File::ensureDirectoryExists("{$this->out}/stadiums.jsonl.tmp-test.old/blocked");
    $rows = ['nations' => [['qid' => 'Q21', 'name' => 'England', 'fifa_code' => 'ENG', 'confederation' => 'UEFA', 'sitelinks' => 170]], 'stadiums' => [], 'clubs' => [], 'people' => []];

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

it('writes under a random temporary suffix by default, and only the files it is given', function () {
    $rows = ['nations' => [['qid' => 'Q21', 'name' => 'England', 'fifa_code' => 'ENG', 'confederation' => 'UEFA', 'sitelinks' => 170]], 'stadiums' => [], 'clubs' => [], 'people' => []];

    $written = (new SnapshotWriter)->write($this->out, $rows);

    expect(array_keys(fetchedFiles($this->out)))->toBe(['clubs.jsonl', 'nations.jsonl', 'people.jsonl', 'stadiums.jsonl'])
        ->and($written['nations.jsonl'])->toBe(['rows' => 1, 'bytes' => mb_strlen('{"qid":"Q21","name":"England","fifa_code":"ENG","confederation":"UEFA","sitelinks":170}'."\n")])
        ->and($written['people.jsonl'])->toBe(['rows' => 0, 'bytes' => 0])
        ->and(File::get("{$this->out}/nations.jsonl"))->toBe('{"qid":"Q21","name":"England","fifa_code":"ENG","confederation":"UEFA","sitelinks":170}'."\n");
});

it('prints one line, writes nothing and fails when Wikidata answers HTTP 500', function () {
    // A 500 is not retried; the RequestException message spans several lines (status line, then the body).
    Http::fake(['*.wikidata.org/*' => Http::response("Internal Server Error\n\nTry again later", 500)]);

    $exit = Artisan::call('catalogue:fetch', ['--path' => $this->out]);

    // The last line is the failure; before it only progress lines, and no "gathered" line: nothing was answered.
    expect($exit)->toBe(1)
        ->and(Artisan::output())->toEndWith("Nothing written: HTTP request returned status code 500: Internal Server Error Try again later\n")
        ->not->toContain('Raw answers gathered')
        ->and(File::exists($this->out))->toBeFalse();
});

it('waits the Retry-After of a throttled SPARQL query and finishes the fetch', function () {
    // 2026-12-01, the first real fetch: HTTP 429 with Retry-After 120, which the content tools' 60 s limit refused.
    $throttled = new ArrayObject;
    Http::fake(function (Request $request) use ($throttled) {
        if (str_starts_with($request->url(), 'https://query.wikidata.org/sparql?') && ! $throttled->count()) {
            $throttled[] = 1;

            return Http::response('Too many requests', 429, ['Retry-After' => '120']);
        }

        return null;
    });
    fakeCatalogueWikidata();

    $exit = Artisan::call('catalogue:fetch', ['--path' => $this->out]);

    expect($exit)->toBe(0)
        ->and($throttled->count())->toBe(1);
    Sleep::assertSlept(fn ($duration) => (int) $duration->totalSeconds === 120, 1);
});

/**
 * Registers a Wikidata fake that counts every request and answers HTTP 500 to each one after the first $failAfter
 * (null: never); stack the recorded answers on top with fakeCatalogueWikidata().
 *
 * @return ArrayObject<string, int|null> sent (every request, failed ones too), failed, failAfter
 */
function trackWikidata(?int $failAfter = null): ArrayObject
{
    $state = new ArrayObject(['sent' => 0, 'failed' => 0, 'failAfter' => $failAfter]);
    Http::fake(function (Request $request) use ($state) {
        if (! str_contains($request->url(), 'wikidata.org')) {
            return null;
        }
        $state['sent']++;
        if ($state['failAfter'] !== null && $state['sent'] > $state['failAfter']) {
            $state['failed']++;

            return Http::response('Internal Server Error', 500);
        }

        return null;
    });

    return $state;
}

/** @return list<string> the names of the answer files of a run directory */
function savedAnswers(string $dir): array
{
    return File::isDirectory("{$dir}/answers") ? collect(File::files("{$dir}/answers"))->map(fn (SplFileInfo $f) => $f->getFilename())->sort()->values()->all() : [];
}

it('saves every answer in the run directory as it arrives, so a fetch that fails keeps the earlier ones', function (int $failAfter) {
    $state = trackWikidata($failAfter);
    fakeCatalogueWikidata();
    Carbon::setTestNow('2026-12-02 10:00:00');

    $exit = Artisan::call('catalogue:fetch', ['--path' => $this->out]);

    $dir = "{$this->runs}/20261202-100000/wikidata";
    $output = Artisan::output();
    expect($exit)->toBe(1)
        ->and($output)->toContain('Nothing written: HTTP request returned status code 500')
        ->toContain("Raw answers gathered before the failure: {$dir}")
        ->toContain("Continue it with: php artisan catalogue:fetch --resume={$dir}")
        ->and(File::exists($this->out))->toBeFalse()
        // Every request that was answered is on disk, the failed one is not; nothing waited for the end of the run.
        ->and($state['failed'])->toBe(1)
        ->and(count(savedAnswers($dir)))->toBe($failAfter)
        ->and(File::exists("{$dir}/items.json"))->toBeFalse();
    // They hold the bodies as Wikidata sent them.
    foreach (File::files("{$dir}/answers") as $file) {
        $body = json_decode((string) gzdecode(File::get($file->getPathname())), true, flags: JSON_THROW_ON_ERROR);
        expect($body)->toHaveKey(str_starts_with($file->getFilename(), 'sparql-') ? 'results' : 'entities');
    }
})->with([
    'in the first requests' => [3],
    'among the entity requests' => [12],
    'late in the run' => [40],
]);

it('continues a failed run with --resume: only the missing requests go to Wikidata and the snapshot is the one of a run that never failed', function () {
    $state = trackWikidata();
    fakeCatalogueWikidata();
    Carbon::setTestNow('2026-12-02 10:00:00');
    runCatalogueFetch();
    $requests = $state['sent'];
    $expected = fetchedFiles($this->out);
    expect($requests)->toBeGreaterThan(40);

    // The same run, failing half way; then continued a week later.
    File::deleteDirectory($this->out);
    File::deleteDirectory($this->runs);
    $state['sent'] = 0;
    $state['failAfter'] = intdiv($requests, 2);
    Carbon::setTestNow('2026-12-02 11:00:00');
    expect(Artisan::call('catalogue:fetch', ['--path' => $this->out]))->toBe(1)
        ->and(File::exists($this->out))->toBeFalse();
    $dir = "{$this->runs}/20261202-110000/wikidata";
    $saved = count(savedAnswers($dir));
    expect($saved)->toBe(intdiv($requests, 2));

    $state['sent'] = 0;
    $state['failAfter'] = null;
    Carbon::setTestNow('2026-12-09 12:00:00');
    $exit = Artisan::call('catalogue:fetch', ['--path' => $this->out, '--resume' => $dir]);
    $output = Artisan::output();

    expect($exit)->toBe(0, $output)
        ->and($output)->toContain("Resuming {$dir}: {$saved} saved answers are reused")
        ->and($state['sent'])->toBe($requests - $saved)
        ->and(test()->unrecorded->getArrayCopy())->toBe([])
        // The facts are retrieved on the day the run began, whatever day it was continued.
        ->and(fetchedFiles($this->out))->toBe($expected)
        // Written into the run it continues, which now holds every answer and the run's files.
        ->and(count(savedAnswers($dir)))->toBe($requests)
        ->and(File::exists("{$dir}/items.json"))->toBeTrue()
        ->and(File::exists("{$dir}/candidates.jsonl"))->toBeTrue()
        ->and(File::directories($this->runs))->toHaveCount(1);

    // A finished run continued again asks for nothing and changes no byte.
    $state['sent'] = 0;
    expect(Artisan::call('catalogue:fetch', ['--path' => $this->out, '--resume' => '20261202-110000']))->toBe(0)
        ->and($state['sent'])->toBe(0)
        ->and(fetchedFiles($this->out))->toBe($expected);
});

it('continues a run with items it saved under other batches, so a person added since needs a request only for what no saved answer holds', function () {
    $state = trackWikidata();
    fakeCatalogueWikidata();
    Carbon::setTestNow('2026-12-02 10:00:00');
    runCatalogueFetch();
    $dir = "{$this->runs}/20261202-100000/wikidata";
    $first = fetchedFiles($this->out);
    $idsOf = fn (array $requests): array => collect($requests)
        ->filter(fn (Request $r) => str_starts_with($r->url(), 'https://www.wikidata.org/w/api.php?'))
        ->flatMap(fn (Request $r) => explode('|', (string) $r['ids']))->unique()->values()->all();
    $held = $idsOf(catalogueFetchRequests());
    $sent = count(catalogueFetchRequests());
    expect($state['sent'])->toBeGreaterThan(40);

    // A committed file now references Q152286, a candidate of the first run: the people phase asks for another set of
    // ids than the first run did, and the candidates phase for fewer. Q152286 played for teams the first run never
    // read, since a candidate's spells are not read.
    File::ensureDirectoryExists("{$this->out}/openfootball");
    File::put("{$this->out}/openfootball/goals.jsonl", '{"match":"m","team":"Q47762","scorer":"Q152286","scorer_name":"X","minute":1,"stoppage":null,"penalty":false,"own_goal":false,"ref":"r","retrieved":"2026-12-01"}'."\n");
    Carbon::setTestNow('2026-12-09 12:00:00');
    $exit = Artisan::call('catalogue:fetch', ['--path' => $this->out, '--resume' => $dir]);
    $output = Artisan::output();

    $asked = $idsOf(array_slice(catalogueFetchRequests(), $sent));
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('items read from the saved answers')
        ->and(test()->unrecorded->getArrayCopy())->toBe([])
        ->and($asked)->not->toBeEmpty()
        ->and(array_intersect($asked, $held))->toBe([])
        ->and(fetchedRows('people'))->toHaveKey('Q152286');
    // What the first run wrote stays.
    $second = fetchedFiles($this->out);
    foreach (['nations.jsonl', 'editions.jsonl', 'competitions.jsonl'] as $file) {
        expect($second[$file])->toBe($first[$file]);
    }
});

it('finds the run to continue by the directory a failed run printed, its Ymd-His name or its wikidata folder', function () {
    fakeCatalogueWikidata();
    Carbon::setTestNow('2026-12-02 10:00:00');
    runCatalogueFetch();
    $dir = "{$this->runs}/20261202-100000/wikidata";

    foreach ([$dir, "{$this->runs}/20261202-100000", '20261202-100000', '20261202-100000/wikidata'] as $value) {
        expect(App\Console\Commands\CatalogueFetch::resumeDir($value))->toBe($dir);
    }
});

it('refuses --resume without saved answers, for another source and for no directory, before any request', function (array $options, string $line) {
    Http::fake();

    $exit = Artisan::call('catalogue:fetch', ['--path' => $this->out, ...$options]);

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain($line)
        ->and(File::exists($this->out))->toBeFalse();
    Http::assertNothingSent();
})->with([
    'a directory that does not exist' => [['--resume' => '/nonexistent/run'], '--resume: no run directory with saved answers'],
    'a run name nobody made' => [['--resume' => '20200101-000000'], '--resume: no run directory with saved answers'],
    'a source that is not wikidata' => [['--resume' => 'x', '--source' => 'martj42'], '--resume continues a --source=wikidata run only.'],
]);

it('refuses --resume of a directory whose answers folder is empty', function () {
    $dir = "{$this->runs}/20261202-100000/wikidata";
    File::ensureDirectoryExists("{$dir}/answers");
    Http::fake();

    $exit = Artisan::call('catalogue:fetch', ['--path' => $this->out, '--resume' => $dir]);

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain("--resume: {$dir} holds no saved answers");
    Http::assertNothingSent();
});

it('prints one line per phase and per batch with the time, the request count and the memory', function () {
    $state = trackWikidata();
    fakeCatalogueWikidata();

    $output = runCatalogueFetch();

    $lines = explode("\n", $output);
    $progress = array_values(array_filter($lines, fn (string $line) => preg_match('/^\[\d{2}:\d{2}:\d{2}\] .+ \| memory \d+ MB \(peak \d+ MB\)$/', $line) === 1));
    // A phase line for each phase, an items line for each wbgetentities batch, a SPARQL line for each query.
    foreach (['content pack entities', 'competitions', 'editions', 'edition teams', 'people by sitelinks', 'people', 'national team player candidates', 'teams', 'stadiums', 'nations', 'sitelinks'] as $phase) {
        expect($output)->toContain("] phase: {$phase} |");
    }
    expect($output)->toContain('people by sitelinks: SPARQL query range 1/3 (')
        ->toContain('people by sitelinks: SPARQL query range 3/3 (')
        ->toMatch('/\] sitelinks: SPARQL query 1\/\d+ \(\d+ rows, request \d+\) \| memory/')
        ->toMatch('/people: items batch 1\/\d+ \(\d+ ids, \d+ items read, request \d+\) \| memory/')
        ->toMatch('/members of the clubs of the league editions: SPARQL query 1\/\d+ \(Q\d+\) \(\d+ rows, request \d+\)/');
    // Each request has its line: the SPARQL and batch lines together are as many as the requests sent.
    $requestLines = array_filter($progress, fn (string $line) => preg_match('/(SPARQL|items batch)/', $line) === 1);
    expect(count($requestLines))->toBe($state['sent'])
        // Written before the file table, which stays as it was.
        ->and($output)->toContain('writing the raw run and the snapshot')
        ->toContain('Written to '.$this->out)
        ->toContain('Peak memory: ');
});

it('writes the trimmed answers of the run as fixtures with --record, the SPARQL rows read from the saved answers', function () {
    fakeCatalogueWikidata();
    $record = storage_path('framework/testing/catalogue-fetch-record-'.Str::random(10));

    try {
        runCatalogueFetch(['--record' => $record]);

        $entities = json_decode(File::get("{$record}/entities.json"), true, flags: JSON_THROW_ON_ERROR);
        $queries = json_decode(File::get("{$record}/sparql-queries.json"), true, flags: JSON_THROW_ON_ERROR);
        $recorded = json_decode(File::get(FETCH_FIXTURES.'/sparql-queries.json'), true, flags: JSON_THROW_ON_ERROR);
        $edition = CatalogueFetcher::editionsQuery(Competitions::ALL['premier_league']['qid']);
        expect(array_keys($entities))->toBe(collect(array_keys($entities))->sortBy(fn (string $qid) => (int) mb_substr($qid, 1))->values()->all())
            ->and($entities)->toHaveKey('Q11571')
            ->and($entities['Q11571']['id'])->toBe('Q11571')
            ->and($queries)->toHaveKey($edition)
            ->and($queries[$edition])->toBe($recorded[$edition]);
    } finally {
        File::deleteDirectory($record);
    }
});

it('keeps the memory of a fetch of thousands of people far below a PHP array per item', function () {
    // 2026-12-02: the first real fetch held every trimmed item as an array (about 25 to 110 KB each) and ran out of its
    // 3 GB after 70 minutes. Before the item store, 1,500 people like this one were 170 MB over the start (3,000: 349 MB,
    // 6,000: 685 MB); now they are kept compressed.
    $entities = fetchFixtureEntities();
    $base = collect($entities)->first(fn (array $e) => count($e['claims']['P54'] ?? []) >= 8 && count($e['claims']['P54'] ?? []) <= 10);
    $changes = [];
    $rows = [];
    for ($i = 0; $i < 1500; $i++) {
        $qid = 'Q'.(90000000 + $i);
        $changes[$qid] = function (array $_) use ($base, $qid, $i) {
            $clone = $base;
            $clone['id'] = $qid;
            $clone['labels']['en']['value'] = "Synthetic Player {$i}";
            foreach ($clone['claims']['P54'] as $k => $statement) {
                $clone['claims']['P54'][$k]['id'] = "{$qid}\${$k}";
            }

            return $clone;
        };
        $rows[] = ['item' => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/'.$qid], 'sitelinks' => ['value' => '40']];
    }
    fakeCatalogueWikidata($changes, $rows);
    // The fake keeps every request and response of the run (the answers as JSON strings); the fetch is what is measured.
    $factory = Http::getFacadeRoot();
    (new ReflectionProperty($factory, 'recording'))->setValue($factory, false);
    $this->unrecorded = new ArrayObject;
    gc_collect_cycles();
    $before = memory_get_usage();
    memory_reset_peak_usage();

    $exit = Artisan::call('catalogue:fetch', ['--path' => $this->out]);

    $peak = (memory_get_peak_usage() - $before) / 1048576;
    expect($exit)->toBe(0, Artisan::output())
        ->and(count(fetchedRows('people')))->toBeGreaterThanOrEqual(1500)
        ->and($peak)->toBeLessThan(80, sprintf('peak %.1f MB above the start', $peak));
});

it('writes the raw run only to the temporary runs path every test starts with', function () {
    // tests/TestCase.php points catalogue.runs_path at a directory under storage/framework/testing that it removes, so no
    // test writes into storage/app/catalogue-runs (127 test runs left their raw answers there before).
    config(['catalogue.runs_path' => $this->defaultRuns]);
    $real = storage_path('app/catalogue-runs');
    $before = File::isDirectory($real) ? File::directories($real) : [];
    fakeCatalogueWikidata();
    Carbon::setTestNow('2026-12-02 10:00:00');

    try {
        $exit = Artisan::call('catalogue:fetch', ['--path' => $this->out]);
        $after = File::isDirectory($real) ? File::directories($real) : [];
    } finally {
        // What a broken TestCase leaves behind is removed here, so a failing run does not add to the pile.
        foreach (File::isDirectory($real) ? array_diff(File::directories($real), $before) : [] as $leaked) {
            File::deleteDirectory($leaked);
        }
    }

    expect($exit)->toBe(0)
        ->and($this->defaultRuns)->not->toBe($real)
        ->and($this->defaultRuns)->toStartWith(storage_path('framework/testing/'))
        ->and($after)->toBe($before)
        ->and(File::exists("{$this->defaultRuns}/20261202-100000/wikidata/items.json"))->toBeTrue();
});

it('leaves the old snapshot in place when the fetch fails', function () {
    File::ensureDirectoryExists($this->out);
    foreach (SNAPSHOT_FILES as $kind) {
        File::put("{$this->out}/{$kind}.jsonl", "old\n");
    }
    Http::fake(['query.wikidata.org/*' => Http::response('', 500)]);

    $this->artisan('catalogue:fetch', ['--path' => $this->out])->assertFailed();

    expect(fetchedFiles($this->out))->toBe(collect(SNAPSHOT_FILES)->mapWithKeys(fn (string $kind) => ["{$kind}.jsonl" => "old\n"])->sortKeys()->all());
});

/** @return array<string, mixed> a P54 statement at a team, with the P580 and P582 times at the precision given */
function spellStatement(string $team, ?array $start = null, ?array $end = null, array $extra = []): array
{
    $time = fn (string $property, array $value) => [[
        'snaktype' => 'value', 'property' => $property,
        'datavalue' => ['type' => 'time', 'value' => ['time' => $value[0], 'precision' => $value[1]]],
    ]];
    $statement = itemStatement('P54', $team);
    foreach (['P580' => $start, 'P582' => $end] as $property => $value) {
        if ($value !== null) {
            $statement['qualifiers'][$property] = $time($property, $value);
        }
    }

    $statement['qualifiers'] = [...($statement['qualifiers'] ?? []), ...($extra['qualifiers'] ?? [])];
    unset($extra['qualifiers']);

    return [...$statement, ...$extra];
}

/** @return array<string, mixed> a quantity qualifier snak (P1350, P1351) */
function amountSnak(string $property, string $amount): array
{
    return ['snaktype' => 'value', 'property' => $property, 'datavalue' => ['type' => 'quantity', 'value' => ['amount' => $amount, 'unit' => '1']]];
}

/**
 * The hand-reviewed links file next to the snapshot files, where a real run reads it: the West Germany entry of the
 * committed file (the Ireland entries name teams the recordings do not hold).
 */
function putTeamNameLinks(): void
{
    $links = json_decode((string) file_get_contents(database_path('catalogue/team-name-links.json')), true, flags: JSON_THROW_ON_ERROR);
    File::ensureDirectoryExists(test()->out);
    File::put(test()->out.'/team-name-links.json', json_encode(array_values(array_filter($links, fn (array $link) => $link['state'] === 'Q713750'))));
}

it('prints one row per written file, its row count the file\'s line count and its byte size the file\'s size', function () {
    fakeCatalogueWikidata();

    $output = runCatalogueFetch();

    $table = [];
    foreach (explode("\n", $output) as $line) {
        if (preg_match('/^\|\s*(\w+\.jsonl)\s*\|\s*(\d+)\s*\|\s*(\d+)\s*\|$/', $line, $m) === 1) {
            $table[$m[1]] = [(int) $m[2], (int) $m[3]];
        }
    }
    $expected = [];
    foreach (SNAPSHOT_FILES as $kind) {
        $path = "{$this->out}/{$kind}.jsonl";
        $expected["{$kind}.jsonl"] = [count(file($path)), filesize($path)];
    }
    ksort($table);
    ksort($expected);
    expect($table)->toBe($expected)
        ->and(array_keys($table))->toEqualCanonicalizing(array_map(fn (string $kind) => "{$kind}.jsonl", SnapshotWriter::filesOf('wikidata')));
});

it('leaves out an item of a competition that fails the edition rule and lists it with its QID and the rule', function (string $qid, string $line) {
    fakeCatalogueWikidata();

    $output = runCatalogueFetch();

    expect($output)->toContain("Skipped edition {$qid} ({$line}")
        ->and(fetchedRows('editions'))->not->toHaveKey($qid);
    foreach (fetchedFiles($this->out) as $content) {
        expect($content)->not->toContain($qid);
    }
})->with([
    'the junk 2020 Premier League season (no team and no winner)' => ['Q106542969', '2020 Premier League): fails rule 2: no participating team (P1923) and no winner (P1346)'],
    'a Champions League edition with another class (rule 1)' => ['Q330050', '1999–2000 UEFA Champions League): fails rule 1: P31 Q27020041 is none of the edition classes of champions_league (Q123724352)'],
    'the qualifying phase item, which has Q27020041 and 53 teams' => ['Q64547253', '2019–20 UEFA Champions League qualifying phase and play-off round): fails rule 1: P31 Q27020041, Q2122052 is none of'],
    'a cancelled World Cup (rule 2)' => ['Q203851', '1942 FIFA World Cup): fails rule 2'],
    'the 1942 and 1946 World Cups (rule 1)' => ['Q138679595', '1942 and 1946 FIFA World Cup): fails rule 1'],
]);

it('keeps an edition whose P31 is in the competition\'s classes and that has teams or a winner and a date', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    // The 2022-23 Premier League only carries the class Q131459694; the 2015-16 one Q27020041.
    expect(array_keys(fetchedRows('editions')))->toBe(['Q102920', 'Q170645', 'Q284163', 'Q384900', 'Q755113', 'Q1231109', 'Q1488480', 'Q15098367', 'Q18740961', 'Q19346732', 'Q111134726']);
});

it('leaves out an edition with no date (rule 3) or a span of more than two years, and says so', function (Closure $change, string $line) {
    fakeCatalogueWikidata(['Q19346732' => $change]);

    $output = runCatalogueFetch();

    expect($output)->toContain("Skipped edition Q19346732 (2015–16 Premier League): {$line}")
        ->and(fetchedRows('editions'))->not->toHaveKey('Q19346732');
})->with([
    'no P580, P582 or P585' => [function (array $edition) {
        unset($edition['claims']['P580'], $edition['claims']['P582'], $edition['claims']['P585']);

        return $edition;
    }, 'fails rule 3: no start time (P580), end time (P582) or point in time (P585)'],
    'a start and an end three years apart' => [function (array $edition) {
        $edition['claims']['P582'][0]['mainsnak']['datavalue']['value']['time'] = '+2018-05-15T00:00:00Z';

        return $edition;
    }, 'fails rule 3: start 2015-08-08 and end 2018-05-15 are no calendar year or two consecutive years'],
]);

it('reads the season of an edition with a start and no end from the season its label begins with, and leaves the end empty', function () {
    // As the 2025-26 La Liga item on Wikidata: P580 only. Without an end the dates alone say "2015".
    fakeCatalogueWikidata(['Q19346732' => function (array $edition) {
        unset($edition['claims']['P582'], $edition['claims']['P585']);

        return $edition;
    }]);

    runCatalogueFetch();

    expect(fetchedRow('editions', 'Q19346732'))->toMatchArray(['season' => '2015-16', 'start' => '2015-08-08', 'end' => null]);
});

it('keeps the calendar year of an edition with a start and no end whose label begins with no season', function () {
    fakeCatalogueWikidata(['Q102920' => function (array $edition) {
        unset($edition['claims']['P582'], $edition['claims']['P585']);

        return $edition;
    }]);

    runCatalogueFetch();

    expect(fetchedRow('editions', 'Q102920')['season'])->toBe('2004');
});

it('writes an edition with its season, dates at their precision, the winner and the teams with their statement ids', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    $recorded = fetchFixtureEntities();
    $p3450 = collect($recorded['Q19346732']['claims']['P3450'])->first(fn (array $s) => $s['mainsnak']['datavalue']['value']['id'] === 'Q9448')['id'];
    $edition = fetchedRow('editions', 'Q19346732');
    expect($edition)->toMatchArray([
        'competition' => 'Q9448', 'season' => '2015-16', 'start' => '2015-08-08', 'end' => '2016-05-15',
        'winner' => ['team' => 'Q19481', 'ref' => $recorded['Q19346732']['claims']['P1346'][0]['id']],
        'ref' => $p3450,
        'retrieved' => '2026-12-01',
    ]);
    // The teams are the P1923 teams that are kept clubs, by QID number, with the id of their P1923 statement.
    expect(array_column($edition['teams'], 'team'))->toBe(['Q18656', 'Q18741', 'Q19481'])
        ->and(collect($edition['teams'])->every(fn (array $t) => preg_match('/^Q19346732\$[0-9A-Fa-f-]+$/', $t['ref']) === 1))->toBeTrue();
    expect(fetchedRow('editions', 'Q111134726')['season'])->toBe('2022-23')
        ->and(fetchedRow('editions', 'Q384900')['season'])->toBe('1999-00')
        ->and(fetchedRow('editions', 'Q102920')['season'])->toBe('2004');
});

it('puts the 2022 World Cup\'s 32 teams on its edition from the group items its P527 names, and the groups\' statement as ref', function () {
    fakeCatalogueWikidata();

    $output = runCatalogueFetch();

    // The fixture holds 2 of the 8 groups (each 4 teams) beside the edition's own P1923 for Argentina and France.
    $edition = fetchedRow('editions', 'Q284163');
    $refs = array_column($edition['teams'], 'ref', 'team');
    expect(array_keys($refs))->toBe(['Q47050', 'Q47762', 'Q47774', 'Q79800', 'Q164134', 'Q180857', 'Q184602', 'Q207441', 'Q232731', 'Q987584'])
        ->and($refs['Q47762'])->toStartWith('Q111435467$')       // England: group B
        ->and($refs['Q232731'])->toStartWith('Q111435465$')      // Qatar: group A
        ->and($refs['Q79800'])->toStartWith('Q284163$')          // Argentina: the edition itself
        ->and($edition['winner']['team'])->toBe('Q79800');
    // A part of the edition that is no group item (Q86670164, "Qatar at the 2022 FIFA World Cup") adds no team.
    expect($output)->not->toContain('Q86670164');
});

it('reads the national team of a World Cup before 2022 from the class of its "<Country> at the FIFA World Cup" item', function () {
    // Synthetic cut of the fixtures: the 2018 edition's P1923 items are "Russia at the 2018 FIFA World Cup" and "Egypt
    // at the 2018 FIFA World Cup", whose P31 "Russia at the FIFA World Cup" is a subclass of Russia's national team.
    fakeCatalogueWikidata();

    runCatalogueFetch();

    $edition = fetchedRow('editions', 'Q170645');
    expect(array_column($edition['teams'], 'team'))->toBe(['Q28089', 'Q726080'])
        ->and($edition['winner']['team'])->toBe('Q47774')
        ->and($edition['season'])->toBe('2018');
    expect(fetchedRows('national_teams'))->toHaveKeys(['Q28089', 'Q726080']);
});

it('keeps no winner where Wikidata names two (UEFA Euro 2004), and a winner but no teams where no P1923 is listed', function () {
    fakeCatalogueWikidata();

    $output = runCatalogueFetch();

    expect(fetchedRow('editions', 'Q102920')['winner'])->toBeNull()
        ->and($output)->toContain('Skipped edition Q102920: several winners (Q134925, Q267245), none kept')
        ->and(fetchedRow('editions', 'Q15098367'))->toMatchArray(['teams' => [], 'winner' => ['team' => 'Q42267', 'ref' => fetchFixtureEntities()['Q15098367']['claims']['P1346'][0]['id']]])
        ->and(fetchedRow('editions', 'Q18740961')['teams'])->toBe([])
        ->and(fetchedRow('editions', 'Q18740961')['winner']['team'])->toBe('Q8682');
});

it('writes the eight competitions with their type and nation, and Serie A under its mul label', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    expect(fetchedRows('competitions'))->toBe([
        'Q9448' => ['qid' => 'Q9448', 'name' => 'Premier League', 'type' => 'league', 'nation' => 'Q21', 'sitelinks' => 40],
        'Q13394' => ['qid' => 'Q13394', 'name' => 'Ligue 1', 'type' => 'league', 'nation' => 'Q142', 'sitelinks' => 40],
        'Q15804' => ['qid' => 'Q15804', 'name' => 'Serie A', 'type' => 'league', 'nation' => 'Q38', 'sitelinks' => 40],
        'Q18756' => ['qid' => 'Q18756', 'name' => 'UEFA Champions League', 'type' => 'continental', 'nation' => null, 'sitelinks' => 40],
        'Q19317' => ['qid' => 'Q19317', 'name' => 'FIFA World Cup', 'type' => 'international', 'nation' => null, 'sitelinks' => 40],
        'Q82595' => ['qid' => 'Q82595', 'name' => 'Bundesliga', 'type' => 'league', 'nation' => 'Q183', 'sitelinks' => 40],
        'Q260858' => ['qid' => 'Q260858', 'name' => 'UEFA European Championship', 'type' => 'international', 'nation' => null, 'sitelinks' => 40],
        'Q324867' => ['qid' => 'Q324867', 'name' => 'La Liga', 'type' => 'league', 'nation' => 'Q29', 'sitelinks' => 40],
    ])
        ->and(fetchFixtureEntities()['Q15804']['labels'])->toHaveKey('mul')->not->toHaveKey('en');
});

it('still skips a person that has no English label, a mul label does not stand in for it', function () {
    fakeCatalogueWikidata(['Q10599' => function (array $person) {
        $person['labels'] = ['mul' => ['language' => 'mul', 'value' => 'Sean Dyche']];

        return $person;
    }]);

    $output = runCatalogueFetch();

    expect($output)->toContain('Skipped person Q10599: no English label')
        ->and(fetchedRows('people'))->not->toHaveKey('Q10599')
        ->and(fetchedRows('names'))->not->toHaveKey('Q10599');
});

it('asks wbgetentities for the English and mul labels and no sitelinks', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    $entityRequests = collect(catalogueFetchRequests())->filter(fn (Request $r) => str_starts_with($r->url(), 'https://www.wikidata.org/w/api.php?'));
    expect($entityRequests)->not->toBeEmpty()
        ->and($entityRequests->every(fn (Request $r) => $r['languages'] === 'en|mul'))->toBeTrue()
        ->and($entityRequests->every(fn (Request $r) => $r['props'] === WikidataClient::CATALOGUE_PROPS))->toBeTrue()
        ->and(WikidataClient::CATALOGUE_PROPS)->not->toContain('sitelinks');
});

it('keeps a spell at a senior national team and counts one at a youth team, which is no spell', function () {
    // Synthetic: Sean Dyche given a P54 at Germany's men's (Q43310) and women's (Q154408) national team and at the
    // Italy under-21 team (Q922698, P2094 under-21), which the fixtures reach through another player once already.
    fakeCatalogueWikidata(['Q10599' => function (array $person) {
        $person['claims']['P54'][] = spellStatement('Q43310', ['+2001-00-00T00:00:00Z', 9], ['+2003-00-00T00:00:00Z', 9]);
        $person['claims']['P54'][] = spellStatement('Q154408');
        $person['claims']['P54'][] = spellStatement('Q922698');

        return $person;
    }]);

    $output = runCatalogueFetch();

    $teams = collect(fetchedRow('people', 'Q10599')['spells'])->pluck('team')->all();
    expect($teams)->toContain('Q43310')->toContain('Q154408')->not->toContain('Q922698');
    $national = fetchedRows('national_teams');
    expect($national['Q43310'])->toBe(['qid' => 'Q43310', 'name' => "Germany men's national association football team", 'nation' => 'Q183', 'gender' => 'men', 'sitelinks' => 40])
        ->and($national['Q154408']['gender'])->toBe('women')
        ->and($national['Q154408']['nation'])->toBe('Q183')
        ->and($national)->not->toHaveKey('Q922698');
    // The report counts the statements at the youth team: one from the fixtures' players, one from Dyche.
    expect($output)->toMatch('/\|\s*Q922698\s*\|\s*Italy national under-21 football team\s*\|\s*2\s*\|/');
});

it('puts P1350 and P1351 only in league_apps and league_goals, and says league only', function () {
    fakeCatalogueWikidata();

    $output = runCatalogueFetch();

    $spells = collect(fetchedRow('people', 'Q11571')['spells']);
    $manchester = $spells->firstWhere('ref', 'q11571$074706D5-A77F-4969-AE50-9ECB06D4208E');
    expect($manchester)->toBe([
        'team' => 'Q18656', 'start' => '2003', 'end' => '2009', 'loan' => false,
        'league_apps' => 196, 'league_goals' => 84,
        'ref' => 'q11571$074706D5-A77F-4969-AE50-9ECB06D4208E', 'retrieved' => '2026-12-01',
    ]);
    // A national team spell holds the caps and goals of the same two qualifiers.
    $portugal = $spells->firstWhere('team', 'Q267245');
    expect([$portugal['league_apps'], $portugal['league_goals']])->toBe([234, 146])
        ->and($spells->firstWhere('team', 'Q3434146'))->toMatchArray(['league_apps' => null, 'league_goals' => null]);
    expect($output)->toContain('league only');
});

it('leaves out a P1350 that is no count or that has two values, and says so', function (array $amounts, ?int $expected, ?string $line) {
    fakeCatalogueWikidata(['Q10599' => function (array $person) use ($amounts) {
        $person['claims']['P54'][] = spellStatement('Q18656', ['+2001-00-00T00:00:00Z', 9], ['+2002-00-00T00:00:00Z', 9], [
            'qualifiers' => ['P1350' => array_map(fn (string $amount) => amountSnak('P1350', $amount), $amounts)],
        ]);

        return $person;
    }]);

    $output = runCatalogueFetch();

    $spell = collect(fetchedRow('people', 'Q10599')['spells'])->first(fn (array $s) => $s['team'] === 'Q18656' && $s['start'] === '2001');
    expect($spell['league_apps'])->toBe($expected);
    if ($line !== null) {
        expect($output)->toContain($line);
    }
})->with([
    'one value' => [['+12'], 12, null],
    'zero' => [['+0'], 0, null],
    'a negative count' => [['-3'], null, 'Skipped P1350 of Q10599: -3 is no whole number from 0 to'],
    'a fraction' => [['+1.5'], null, 'Skipped P1350 of Q10599: +1.5 is no whole number from 0 to'],
    'two values' => [['+12', '+14'], null, 'Skipped P1350 of Q10599: several values (12, 14) on one statement, left out'],
    'above the column' => [['+100000'], null, 'P1350 of Q10599: 100000 is not from 0 to 65535, left out'],
]);

it('keeps the date at its precision, a year-precision P580 as the year', function () {
    fakeCatalogueWikidata(['Q10599' => function (array $person) {
        $person['claims']['P54'][] = spellStatement('Q18656', ['+1999-00-00T00:00:00Z', 9]);

        return $person;
    }]);

    runCatalogueFetch();

    $spell = collect(fetchedRow('people', 'Q10599')['spells'])->first(fn (array $s) => $s['team'] === 'Q18656' && $s['start'] === '1999');
    expect($spell)->toMatchArray(['start' => '1999', 'end' => null]);
});

it('gives West Germany to the national team, dated by the state item\'s P571 and P576, with both statement ids as ref', function () {
    fakeCatalogueWikidata();
    putTeamNameLinks();

    runCatalogueFetch();

    $rows = collect(File::lines("{$this->out}/team_names.jsonl"))->filter()->map(fn (string $l) => json_decode($l, true))
        ->where('team', 'Q43310')->values()->all();
    expect($rows)->toBe([[
        'team' => 'Q43310', 'name' => 'West Germany', 'from' => '1949-05-23', 'to' => '1990-10-03',
        'ref' => 'Q713750$f6a5e53e-4692-6bca-4b68-d0238ace3c68 Q713750$be683c6d-4640-918a-67d1-47c9ca8b41f4',
        'retrieved' => '2026-12-01',
    ]]);
});

it('dates a name of a team by the team\'s own P571 and P576 when the link names the team as its state', function () {
    // Synthetic: Malta's men's team (reached through the FIFA code query) given P571 1882 and P576 1921, as the IFA's
    // Ireland team Q1516237 has on Wikidata.
    $statement = fn (string $property, string $year) => [[
        'mainsnak' => ['snaktype' => 'value', 'property' => $property, 'datavalue' => ['type' => 'time', 'value' => ['time' => "+{$year}-01-01T00:00:00Z", 'precision' => 9]]],
        'rank' => 'normal', 'id' => "Q188782\${$property}-id",
    ]];
    fakeCatalogueWikidata(['Q188782' => function (array $team) use ($statement) {
        $team['claims']['P571'] = $statement('P571', '1882');
        $team['claims']['P576'] = $statement('P576', '1921');

        return $team;
    }], null, [CatalogueFetcher::fifaNationalTeamsQuery() => ['Q188782']]);
    File::ensureDirectoryExists($this->out);
    File::put("{$this->out}/team-name-links.json", json_encode([['state' => 'Q188782', 'team' => 'Q188782', 'name' => 'Malta']]));

    runCatalogueFetch();

    $rows = collect(File::lines("{$this->out}/team_names.jsonl"))->filter()->map(fn (string $l) => json_decode($l, true))->where('team', 'Q188782')->values()->all();
    expect($rows)->toBe([[
        'team' => 'Q188782', 'name' => 'Malta', 'from' => '1882', 'to' => '1921',
        'ref' => 'Q188782$P571-id Q188782$P576-id', 'retrieved' => '2026-12-01',
    ]]);
});

it('writes a team name for every dated P1448 of a kept club or national team, with its statement id', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    $names = collect(File::lines("{$this->out}/team_names.jsonl"))->filter()->map(fn (string $l) => json_decode($l, true))
        ->where('team', 'Q18656')->values()->all();
    expect(array_column($names, 'name'))->toBe(['Newton Heath LYR Football Club', 'Newton Heath Football Club', 'Manchester United Football Club'])
        ->and($names[0])->toMatchArray(['from' => '1878', 'to' => '1892'])
        ->and($names[2])->toMatchArray(['from' => '1902', 'to' => null])
        ->and($names[2]['ref'])->toMatch('/^Q18656\$[0-9a-f-]+$/');
    // No team name for a nation, a stadium or a place, whatever their P1448.
    $teams = array_unique(array_column(array_map(fn (string $l) => json_decode($l, true), array_filter(iterator_to_array(File::lines("{$this->out}/team_names.jsonl")))), 'team'));
    expect(array_diff($teams, [...array_keys(fetchedRows('clubs')), ...array_keys(fetchedRows('national_teams'))]))->toBe([]);
});

it('refuses a team-name-links.json that is no list of state, team and name', function (string $content, string $line) {
    fakeCatalogueWikidata();
    File::ensureDirectoryExists($this->out);
    File::put("{$this->out}/team-name-links.json", $content);

    $this->artisan('catalogue:fetch', ['--path' => $this->out])
        ->expectsOutputToContain($line)
        ->assertFailed();

    expect(File::exists("{$this->out}/people.jsonl"))->toBeFalse();
})->with([
    'not json' => ['{', 'not valid JSON'],
    'an object' => ['{"state": "Q1"}', 'not one top-level array'],
    'a QID that is none' => ['[{"state": "Q713750", "team": "Germany", "name": "West Germany"}]', 'entry 0 needs a "state" and a "team" QID and a "name"'],
    'no name' => ['[{"state": "Q713750", "team": "Q43310", "name": " "}]', 'entry 0 needs a "state" and a "team" QID and a "name"'],
]);

it('writes names.jsonl with the label first and the English aliases after it, for every person, national team and club', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    $names = fetchedRows('names');
    expect($names['Q11571']['names'])->toBe(['Cristiano Ronaldo', 'Cristiano Ronaldo dos Santos Aveiro', 'CR7'])
        ->and($names['Q43310']['names'][0])->toBe("Germany men's national association football team")
        ->and($names['Q43310']['names'])->toContain('West Germany national football team');
    foreach ($names as $qid => $row) {
        expect($row['names'])->toBe(array_values(array_unique($row['names'])))
            ->and(isset(fetchedRows('people')[$qid]) || isset(fetchedRows('national_teams')[$qid]) || isset(fetchedRows('clubs')[$qid]))->toBeTrue();
    }
    // Resolution reads a club's label and aliases from here, so openfootball's "Arsenal FC" meets Wikidata's club.
    expect($names['Q7156']['names'][0])->toBe(fetchedRows('clubs')['Q7156']['name'])
        ->and(count($names))->toBe(count(fetchedRows('people')) + count(fetchedRows('national_teams')) + count(fetchedRows('clubs')));
});

it('leaves an English alias of more than 150 characters out of names.jsonl, as Wikidata holds one pasted from a page', function () {
    $junk = str_repeat('x', 151);
    $ronaldo = fn (array $player) => [...$player, 'aliases' => ['en' => [
        ['language' => 'en', 'value' => 'CR7'],
        ['language' => 'en', 'value' => $junk],
        ['language' => 'en', 'value' => str_repeat('y', 150)],
    ]]];
    fakeCatalogueWikidata(['Q11571' => $ronaldo]);

    runCatalogueFetch();

    $names = fetchedRows('names')['Q11571']['names'];
    expect($names)->toBe(['Cristiano Ronaldo', 'CR7', str_repeat('y', 150)]);
    expectCleanSnapshot();
});

it('asks for the national teams that carry a FIFA code and writes the senior ones no player\'s P54 reaches, with their nation', function () {
    // Synthetic: the query answers Malta's men's team, which no player of the recording has a P54 for. The real fetch
    // found Singapore, Lesotho, Mongolia and about sixty more nations this way (2026-12-02).
    fakeCatalogueWikidata([], null, [CatalogueFetcher::fifaNationalTeamsQuery() => ['Q188782']]);

    runCatalogueFetch();

    $asked = collect(catalogueFetchRequests())->filter(fn (Request $r) => str_starts_with($r->url(), 'https://query.wikidata.org/sparql?') && (string) $r['query'] === CatalogueFetcher::fifaNationalTeamsQuery());
    expect($asked)->toHaveCount(1)
        ->and(fetchedRow('national_teams', 'Q188782'))->toMatchArray(['nation' => 'Q233', 'gender' => 'men'])
        ->and(fetchedRow('nations', 'Q233'))->toMatchArray(['fifa_code' => 'MLT'])
        ->and(fetchedRows('names'))->toHaveKey('Q188782');
    expectCleanSnapshot();
});

it('adds the label and the English aliases of its nation to the names of a national team that is the only men\'s team of the nation', function () {
    $malta = fn (array $nation) => [...$nation, 'aliases' => ['en' => [
        ['language' => 'en', 'value' => 'Republic of Malta'],
        ['language' => 'en', 'value' => 'Malta'],
    ]]];
    fakeCatalogueWikidata(['Q233' => $malta], null, [CatalogueFetcher::fifaNationalTeamsQuery() => ['Q188782']]);

    runCatalogueFetch();

    $names = fetchedRows('names')['Q188782']['names'];
    expect($names[0])->toBe(fetchedRow('national_teams', 'Q188782')['name'])
        ->and(array_slice($names, -2))->toBe(['Malta', 'Republic of Malta'])
        ->and($names)->toBe(array_values(array_unique($names)));
    // The nation has no name of its own in names.jsonl: only people, national teams and clubs do.
    expect(fetchedRows('names'))->not->toHaveKey('Q233');
});

it('takes a nation\'s FIFA code from its men\'s teams, so a women\'s team with another code does not drop it (Singapore SIN, SGP)', function () {
    $women = function (array $entity, array $all) {
        $team = ['id' => 'Q99999998', 'labels' => ['en' => ['language' => 'en', 'value' => 'Malta women\'s national football team']]] + $all['Q188782'];
        $team['claims']['P3441'] = [['mainsnak' => ['snaktype' => 'value', 'datavalue' => ['value' => 'MLX']], 'rank' => 'normal', 'id' => 'Q99999998$A']];
        $team['claims']['P2094'] = [['mainsnak' => ['snaktype' => 'value', 'datavalue' => ['value' => ['id' => 'Q606060']]], 'rank' => 'normal', 'id' => 'Q99999998$B']];

        return $team;
    };
    fakeCatalogueWikidata(['Q99999998' => $women], null, [CatalogueFetcher::fifaNationalTeamsQuery() => ['Q188782', 'Q99999998']]);

    runCatalogueFetch();

    expect(fetchedRow('national_teams', 'Q99999998'))->toMatchArray(['nation' => 'Q233', 'gender' => 'women'])
        ->and(fetchedRow('nations', 'Q233')['fifa_code'])->toBe('MLT');
});

it('keeps a FIFA code two nations claim for the one that has a confederation, and drops it from the others (Algeria and the Algerian team item)', function () {
    // Denmark (no national team in the recording, so no confederation) is given Malta's code.
    $denmark = fn (array $nation) => [...$nation, 'claims' => [...($nation['claims'] ?? []), 'P3441' => [['mainsnak' => ['snaktype' => 'value', 'datavalue' => ['value' => 'MLT']], 'rank' => 'normal', 'id' => 'Q35$X']]]];
    fakeCatalogueWikidata(['Q35' => $denmark], null, [CatalogueFetcher::fifaNationalTeamsQuery() => ['Q188782']]);

    runCatalogueFetch();

    expect(fetchedRow('nations', 'Q233'))->toMatchArray(['fifa_code' => 'MLT', 'confederation' => 'UEFA'])
        ->and(fetchedRow('nations', 'Q35'))->toMatchArray(['fifa_code' => null, 'confederation' => null]);
});

it('adds no nation names to a national team when the nation has another men\'s team, so Algeria stays the Algerian team', function () {
    $second = fn (array $entity, array $all) => ['id' => 'Q99999999', 'labels' => ['en' => ['language' => 'en', 'value' => 'Second Malta men\'s team']]] + $all['Q188782'];
    $malta = fn (array $nation) => [...$nation, 'aliases' => ['en' => [['language' => 'en', 'value' => 'Republic of Malta']]]];
    fakeCatalogueWikidata(['Q99999999' => $second, 'Q233' => $malta], null, [CatalogueFetcher::fifaNationalTeamsQuery() => ['Q188782', 'Q99999999']]);

    runCatalogueFetch();

    expect(fetchedRow('national_teams', 'Q99999999')['nation'])->toBe('Q233')
        ->and(fetchedRows('names')['Q188782']['names'])->not->toContain('Republic of Malta')
        ->and(fetchedRows('names')['Q99999999']['names'])->not->toContain('Republic of Malta');
});

it('keeps the two Ireland names dated: Ireland of the IFA until 1921 and of the FAI from 1924, each by its own P571 and P576', function () {
    $links = json_decode((string) file_get_contents(database_path('catalogue/team-name-links.json')), true, flags: JSON_THROW_ON_ERROR);

    expect($links)->toContain(['state' => 'Q1516237', 'team' => 'Q1516237', 'name' => 'Ireland'])
        ->and($links)->toContain(['state' => 'Q163547', 'team' => 'Q163547', 'name' => 'Ireland']);
});

it('keeps the players of the national teams of the editions out of people.jsonl, in the run\'s candidates.jsonl with their names', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    $runs = File::directories($this->runs);
    expect($runs)->toHaveCount(1);
    $candidates = collect(File::lines("{$runs[0]}/wikidata/candidates.jsonl"))->filter()->map(fn (string $l) => json_decode($l, true))->keyBy('qid');
    expect($candidates)->not->toBeEmpty()
        ->and($candidates->keys()->all())->toContain('Q152286', 'Q257025')
        ->and(array_keys($candidates['Q152286']))->toBe([...SnapshotWriter::KEYS['people'], 'names']);
    // England's two candidates are in no snapshot file; Beckham, a candidate too, is in people.jsonl as before.
    foreach (['Q152286', 'Q152832'] as $qid) {
        expect(fetchedRows('people'))->not->toHaveKey($qid)
            ->and(fetchedRows('names'))->not->toHaveKey($qid);
    }
    expect(fetchedRows('people'))->toHaveKey('Q10520');
});

it('keeps a candidate that a committed openfootball or martj42 file references in people.jsonl and names.jsonl', function (string $file, string $row) {
    fakeCatalogueWikidata();
    File::ensureDirectoryExists(dirname("{$this->out}/{$file}.jsonl"));
    File::put("{$this->out}/{$file}.jsonl", $row."\n");

    runCatalogueFetch();

    expect(fetchedRows('people'))->toHaveKey('Q152286')
        ->and(fetchedRows('names'))->toHaveKey('Q152286')
        ->and(File::exists("{$this->out}/{$file}.jsonl"))->toBeTrue();
})->with([
    'an openfootball goal scorer' => ['openfootball/goals', '{"match":"m","team":"Q47762","scorer":"Q152286","scorer_name":"X","minute":1,"stoppage":null,"penalty":false,"own_goal":false,"ref":"r","retrieved":"2026-12-01"}'],
    'an openfootball squad member' => ['openfootball/squads', '{"competition":"world_cup","season":"2018","team":"Q47762","person":"Q152286","name":"X","shirt":1,"born":null,"ref":"r","retrieved":"2026-12-01"}'],
    'a martj42 goal scorer' => ['martj42/goals', '{"match":"m","team":"Q47762","scorer":"Q152286","scorer_name":"X","minute":1,"penalty":false,"own_goal":false,"ref":"r","retrieved":"2026-12-01"}'],
]);

it('writes the raw data of the run under the runs path, never into the catalogue directory', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    $runs = File::directories($this->runs);
    expect($runs)->toHaveCount(1)
        ->and(basename($runs[0]))->toMatch('/^\d{8}-\d{6}$/');
    $files = collect(File::files("{$runs[0]}/wikidata"))->map(fn (SplFileInfo $f) => $f->getFilename())->all();
    expect($files)->toContain('items.json', 'candidates.jsonl', 'queries.json', 'run.json')
        ->not->toContain('sparql-001.json');
    $items = json_decode(File::get("{$runs[0]}/wikidata/items.json"), true, flags: JSON_THROW_ON_ERROR);
    expect($items['Q11571'])->toBe(fetchFixtureEntities()['Q11571']['lastrevid']);
    // queries.json names the answer file of every SPARQL query.
    $queries = json_decode(File::get("{$runs[0]}/wikidata/queries.json"), true, flags: JSON_THROW_ON_ERROR);
    expect($queries)->not->toBe([])
        ->and(array_values($queries))->toContain(CatalogueFetcher::editionsQuery(Competitions::ALL['premier_league']['qid']));
    foreach (array_keys($queries) as $key) {
        expect(savedAnswers("{$runs[0]}/wikidata"))->toContain("{$key}.json.gz");
    }
    expect(json_decode(File::get("{$runs[0]}/wikidata/run.json"), true))->toBe(['retrieved' => Carbon::now()->toDateString()]);
    // Nothing of it in the catalogue directory: only the snapshot files.
    expect(array_keys(fetchedFiles($this->out)))->toBe(collect(SNAPSHOT_FILES)->map(fn (string $k) => "{$k}.jsonl")->sort()->values()->all());
});

it('sends every Wikidata request with the FootyKnowledge User-Agent and never through a pool', function () {
    fakeCatalogueWikidata();

    runCatalogueFetch();

    foreach (catalogueFetchRequests() as $request) {
        expect($request->header('User-Agent')[0] ?? '')->toStartWith('FootyKnowledge/1.0 (');
    }
    expect(File::get(app_path('Content/Wikidata/WikidataClient.php')))->not->toContain('->pool(');
});

it('writes no byte on a second fetch, also on another day', function () {
    fakeCatalogueWikidata();
    Carbon::setTestNow('2026-12-01 10:00:00');
    runCatalogueFetch();
    $first = fetchedFiles($this->out);

    Carbon::setTestNow('2026-12-09 10:00:00');
    runCatalogueFetch();

    expect(fetchedFiles($this->out))->toBe($first)
        ->and($first['people.jsonl'])->toContain('"retrieved":"2026-12-01"')->not->toContain('2026-12-09');
});

it('gives a fact that changed the date of the day it was fetched, and keeps the rest', function () {
    fakeCatalogueWikidata();
    Carbon::setTestNow('2026-12-01 10:00:00');
    runCatalogueFetch();

    // Ronaldo's spell at Manchester United ends a year later on Wikidata now. A new fake, or the first one answers.
    $this->app->forgetInstance(Illuminate\Http\Client\Factory::class);
    Http::clearResolvedInstance(Illuminate\Http\Client\Factory::class);
    Http::preventStrayRequests();
    fakeCatalogueWikidata(['Q11571' => function (array $person) {
        // A new revision, or the client's cache of the first run answers.
        $person['lastrevid']++;
        foreach ($person['claims']['P54'] as $i => $statement) {
            if (($statement['id'] ?? '') === 'q11571$074706D5-A77F-4969-AE50-9ECB06D4208E') {
                $person['claims']['P54'][$i]['qualifiers']['P582'][0]['datavalue']['value']['time'] = '+2010-00-00T00:00:00Z';
            }
        }

        return $person;
    }]);
    Carbon::setTestNow('2026-12-09 10:00:00');
    runCatalogueFetch();

    $spells = collect(fetchedRow('people', 'Q11571')['spells']);
    expect($spells->firstWhere('ref', 'q11571$074706D5-A77F-4969-AE50-9ECB06D4208E'))->toMatchArray(['end' => '2010', 'retrieved' => '2026-12-09'])
        ->and($spells->firstWhere('team', 'Q8682'))->toMatchArray(['retrieved' => '2026-12-01']);
});

it('writes the trimmed answers of the run as fixtures with --record, statement ids and mul labels included', function () {
    fakeCatalogueWikidata();
    $record = storage_path('framework/testing/catalogue-fetch-record-'.Str::random(10));

    try {
        runCatalogueFetch(['--record' => $record]);

        $entities = json_decode(File::get("{$record}/entities.json"), true, flags: JSON_THROW_ON_ERROR);
        $queries = json_decode(File::get("{$record}/sparql-queries.json"), true, flags: JSON_THROW_ON_ERROR);
        expect($entities['Q11571']['claims']['P54'][0]['id'])->toBeString()
            ->and($entities['Q15804']['labels'])->toHaveKey('mul')
            ->and($entities['Q11571']['lastrevid'])->toBe(fetchFixtureEntities()['Q11571']['lastrevid'])
            ->and(array_keys($queries))->toContain(CatalogueFetcher::editionsQuery('Q9448'), CatalogueFetcher::membersQuery('Q18656'));
        // Recorded again, the answers are what the fake served.
        expect($entities['Q19346732'])->toBe(fetchFixtureEntities()['Q19346732']);
    } finally {
        File::deleteDirectory($record);
    }
});

it('reads a trimmed entity as the same entity', function () {
    // The fixtures are trimmed, so the fetch trimming them again must change nothing: it is what --record relies on.
    $trim = new ReflectionMethod(CatalogueFetcher::class, 'trim');
    foreach (['Q11571', 'Q18656', 'Q43310', 'Q19346732', 'Q15804'] as $qid) {
        expect($trim->invoke(null, fetchFixtureEntities()[$qid]))->toBe(fetchFixtureEntities()[$qid], $qid);
    }
});

it('allows exactly the sources of FactSource, each CC0', function () {
    $sources = (array) config('catalogue.sources');

    expect(array_keys($sources))->toBe(array_map(fn (FactSource $source) => $source->value, FactSource::cases()));
    foreach ($sources as $key => $source) {
        expect($source['licence'])->toBe('CC0-1.0', $key)
            ->and($source['licence_url'])->toStartWith('https://', $key);
        foreach ($source['repos'] ?? [] as $repo => $licence) {
            expect($repo)->toMatch('#^[\w.-]+/[\w.-]+$#')
                ->and($licence)->toStartWith("https://github.com/{$repo}/blob/");
        }
    }
});

/**
 * A synthetic team item as wbgetentities answers it, for the first-team tests.
 *
 * @param  list<string>  $classes  P31
 * @param  array<string, list<string>>  $links  P361 or P749 by property
 * @param  list<string>  $aliases
 * @return array<string, mixed>
 */
function syntheticTeam(string $qid, string $label, array $classes, array $links = [], array $aliases = []): array
{
    $claims = ['P31' => array_map(fn (string $class) => itemStatement('P31', $class), $classes), 'P641' => [itemStatement('P641', 'Q2736')]];
    foreach ($links as $property => $targets) {
        $claims[$property] = array_map(fn (string $target) => itemStatement($property, $target), $targets);
    }

    return [
        'id' => $qid,
        'lastrevid' => 1,
        'labels' => ['en' => ['language' => 'en', 'value' => $label]],
        'aliases' => $aliases === [] ? [] : ['en' => array_map(fn (string $alias) => ['language' => 'en', 'value' => $alias], $aliases)],
        'claims' => $claims,
    ];
}

/**
 * The 2015-16 Premier League (Q19346732) with the first-team items of Manchester United (Q990000001) and Leicester
 * City (Q990000002) among its teams, Leicester's own P1923 statement gone, and the first-team item of Leicester City as
 * the winner; Sean Dyche (Q10599) with a P54 at each team the first-team tests look at.
 *
 * @return array<string, callable>
 */
function firstTeamChanges(): array
{
    $dates = fn (string $team, string $from, string $to, string $id) => [...spellStatement($team, ["+{$from}-00-00T00:00:00Z", 9], ["+{$to}-00-00T00:00:00Z", 9]), 'id' => $id];

    return [
        'Q990000001' => fn () => syntheticTeam('Q990000001', 'Manchester United first team', ['Q103229495'], ['P361' => ['Q18656']], ['Man Utd first team']),
        'Q990000002' => fn () => syntheticTeam('Q990000002', 'Leicester City first team', ['Q103229495'], ['P749' => ['Q19481']]),
        // A first team whose only parent is a multi-sports club stays a club (APOEL F.C. and APOEL Nicosia).
        'Q990000003' => fn () => syntheticTeam('Q990000003', 'Nicosia first team', ['Q103229495'], ['P361' => ['Q990000004']]),
        'Q990000004' => fn () => syntheticTeam('Q990000004', 'Nicosia multi-sports club', ['Q13580678']),
        // A women's section is a club of its own, whatever it is part of.
        'Q990000005' => fn () => syntheticTeam('Q990000005', 'Manchester United Women', ['Q28140340'], ['P361' => ['Q18656']]),
        // A reserve team on the exclusion list is no first team and no club.
        'Q17521353' => fn () => syntheticTeam('Q17521353', 'Arminia Bielefeld II', ['Q103229495'], ['P361' => ['Q18656']]),
        // First teams without a link on Wikidata, reviewed on TeamClassifier::FIRST_TEAMS.
        'Q97905916' => fn () => syntheticTeam('Q97905916', 'FC Augsburg', ['Q103229495'], [], ['FCA']),
        'Q15755' => fn () => syntheticTeam('Q15755', 'FC Augsburg', ['Q476028', 'Q15944511']),
        'Q19346732' => function (array $edition) {
            $statement = fn (string $team, string $id) => [...itemStatement('P1923', $team), 'id' => $id];
            $edition['claims']['P1923'] = [
                ...array_values(array_filter($edition['claims']['P1923'], fn (array $s) => $s['mainsnak']['datavalue']['value']['id'] !== 'Q19481')),
                $statement('Q990000001', 'Q19346732$FIRST-TEAM-MANCHESTER'),
                $statement('Q990000002', 'Q19346732$FIRST-TEAM-LEICESTER'),
            ];
            $edition['claims']['P1346'] = [[...itemStatement('P1346', 'Q990000002'), 'id' => 'Q19346732$FIRST-TEAM-WINNER']];

            return $edition;
        },
        'Q10599' => function (array $person) use ($dates) {
            $person['claims']['P54'] = [
                ...$person['claims']['P54'],
                $dates('Q990000001', '2001', '2003', 'Q10599$FIRST-TEAM-SPELL'),
                $dates('Q18656', '2001', '2003', 'Q10599$CLUB-SPELL'),
                $dates('Q990000003', '2004', '2005', 'Q10599$NICOSIA'),
                $dates('Q990000005', '2006', '2007', 'Q10599$WOMEN'),
                $dates('Q17521353', '2008', '2009', 'Q10599$RESERVE'),
                $dates('Q97905916', '2010', '2011', 'Q10599$AUGSBURG'),
            ];

            return $person;
        },
    ];
}

it('stands a first-team item for its club: spells, editions, winners and names go to the club, the item is no row of any file', function () {
    fakeCatalogueWikidata(
        firstTeamChanges(),
        queryRows: [CatalogueFetcher::membersQuery('Q990000001') => [], CatalogueFetcher::membersQuery('Q990000002') => []],
    );

    $output = runCatalogueFetch();

    $clubs = fetchedRows('clubs');
    expect($clubs)->toHaveKeys(['Q18656', 'Q19481', 'Q15755', 'Q990000003', 'Q990000005'])
        ->not->toHaveKey('Q990000001')->not->toHaveKey('Q990000002')->not->toHaveKey('Q97905916')->not->toHaveKey('Q17521353');
    // The spell at the first team and the spell at the club, the same years, are one spell at the club.
    $teams = array_values(array_filter(
        spellsOf('Q10599'),
        fn (array $s) => in_array($s['club'], ['Q18656', 'Q990000003', 'Q990000005', 'Q15755', 'Q990000001', 'Q17521353', 'Q97905916'], true),
    ));
    expect($teams)->toBe([
        ['club' => 'Q18656', 'start' => '2001', 'end' => '2003', 'loan' => false],
        ['club' => 'Q990000003', 'start' => '2004', 'end' => '2005', 'loan' => false],
        ['club' => 'Q990000005', 'start' => '2006', 'end' => '2007', 'loan' => false],
        ['club' => 'Q15755', 'start' => '2010', 'end' => '2011', 'loan' => false],
    ]);
    // The edition lists the club once, with its own statement id when it has one, else the first team's; the winner is the club.
    $edition = fetchedRow('editions', 'Q19346732');
    expect($edition['teams'])->toBe([
        ['team' => 'Q18656', 'ref' => 'Q19346732$258EE7AD-0320-4164-AC6D-C0007F0EB18A'],
        ['team' => 'Q18741', 'ref' => 'Q19346732$52DFB37F-715B-4D3A-A8BE-30FF290090A6'],
        ['team' => 'Q19481', 'ref' => 'Q19346732$FIRST-TEAM-LEICESTER'],
    ])->and($edition['winner'])->toBe(['team' => 'Q19481', 'ref' => 'Q19346732$FIRST-TEAM-WINNER']);
    // The club answers to the names of its first team.
    $names = fetchedRow('names', 'Q18656')['names'];
    expect($names)->toContain('Manchester United first team')->toContain('Man Utd first team')->toContain('Manchester United F.C.')
        ->and($names)->toBe(array_values(array_unique($names)))
        ->and(fetchedRow('names', 'Q15755')['names'])->toBe(['FC Augsburg', 'FCA'])
        ->and(fetchedRows('names'))->not->toHaveKey('Q990000001');
    // No file holds an item that stands for its club, and the members of the first team are still asked for.
    foreach (fetchedFiles($this->out) as $file => $content) {
        foreach (['Q990000001', 'Q990000002', 'Q17521353', 'Q97905916'] as $qid) {
            expect($content)->not->toContain($qid, "{$file}: {$qid}");
        }
    }
    $asked = collect(catalogueFetchRequests())->map(fn (Request $r) => $r['query'] ?? null)->filter()->all();
    expect($asked)->toContain(CatalogueFetcher::membersQuery('Q990000001'))->toContain(CatalogueFetcher::membersQuery('Q990000002'))
        ->and($output)->toContain('Skipped team Q990000001 (Manchester United first team): first team of club Q18656')
        ->and($output)->toContain('Skipped team Q990000002 (Leicester City first team): first team of club Q19481')
        ->and($output)->toContain('Skipped team Q97905916 (FC Augsburg): first team of club Q15755')
        ->and($output)->toContain('Skipped team Q990000003 (Nicosia first team): first team that is part of no football club item (P361, P749: Q990000004), kept as a club')
        ->and($output)->not->toContain('Skipped team Q990000005')
        ->and($output)->toContain('Skipped team Q17521353 (Arminia Bielefeld II): excluded');
    expectCleanSnapshot();
});

it('gives the Bundesliga winner of a season once when Wikidata names the club and a first-team item names it again', function () {
    // The winner statements of one edition: the club (preferred) and its first team (normal) make one winner after the first team stands for the club.
    fakeCatalogueWikidata([
        'Q990000001' => fn () => syntheticTeam('Q990000001', 'Manchester United first team', ['Q103229495'], ['P361' => ['Q18656']]),
        'Q19346732' => function (array $edition) {
            $edition['claims']['P1346'] = [
                [...itemStatement('P1346', 'Q18656'), 'id' => 'Q19346732$CLUB-WINNER'],
                [...itemStatement('P1346', 'Q990000001'), 'id' => 'Q19346732$FIRST-TEAM-WINNER'],
            ];

            return $edition;
        },
    ], queryRows: [CatalogueFetcher::membersQuery('Q990000001') => []]);

    $output = runCatalogueFetch();

    expect(fetchedRow('editions', 'Q19346732')['winner'])->toBe(['team' => 'Q18656', 'ref' => 'Q19346732$CLUB-WINNER'])
        ->and($output)->not->toContain('edition Q19346732: several winners');
});

// Sitelinks: the Wikidata sitelink count, the last key of every entity line.

const SITELINK_FILES = ['nations', 'stadiums', 'clubs', 'people', 'national_teams', 'competitions', 'editions'];

/** @return list<array<string, mixed>> the lines of the candidates.jsonl of the one run */
function fetchedCandidates(): array
{
    $runs = File::directories(test()->runs);

    return collect(File::lines("{$runs[0]}/wikidata/candidates.jsonl"))->filter()
        ->map(fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR))->values()->all();
}

it('writes the sitelink count as the last key of every line of every entity file and of the candidates', function () {
    fakeCatalogueWikidata(sitelinks: ['Q11571' => 210, 'Q18656' => 190, 'Q21' => 170, 'Q19346732' => 31, 'Q9448' => 120, 'Q43310' => 90, 'Q152286' => 12]);

    runCatalogueFetch();

    foreach (SITELINK_FILES as $kind) {
        expect(array_key_last(SnapshotWriter::KEYS[$kind]))->toBe(count(SnapshotWriter::KEYS[$kind]) - 1)
            ->and(SnapshotWriter::KEYS[$kind][count(SnapshotWriter::KEYS[$kind]) - 1])->toBe('sitelinks', $kind)
            ->and(fetchedRows($kind))->not->toBe([]);
        foreach (fetchedRows($kind) as $row) {
            expect(array_key_last($row))->toBe('sitelinks', $kind)
                ->and($row['sitelinks'])->toBeInt();
        }
    }
    expect(fetchedRow('people', 'Q11571')['sitelinks'])->toBe(210)
        ->and(fetchedRow('people', 'Q10520')['sitelinks'])->toBe(40)
        ->and(fetchedRow('clubs', 'Q18656')['sitelinks'])->toBe(190)
        ->and(fetchedRow('nations', 'Q21')['sitelinks'])->toBe(170)
        ->and(fetchedRow('editions', 'Q19346732')['sitelinks'])->toBe(31)
        ->and(fetchedRow('competitions', 'Q9448')['sitelinks'])->toBe(120)
        ->and(fetchedRow('national_teams', 'Q43310')['sitelinks'])->toBe(90);
    $candidate = collect(fetchedCandidates())->firstWhere('qid', 'Q152286');
    expect(array_keys($candidate))->toBe([...SnapshotWriter::KEYS['people'], 'names'])
        ->and($candidate['sitelinks'])->toBe(12);
    expectCleanSnapshot();
});

it('asks for the sitelinks of every entity and candidate once, sorted, at most LOOKUP_BATCH a query', function () {
    $state = trackWikidata();
    fakeCatalogueWikidata();

    runCatalogueFetch();

    $qids = collect(SITELINK_FILES)->flatMap(fn (string $kind) => array_keys(fetchedRows($kind)))
        ->merge(array_column(fetchedCandidates(), 'qid'))->unique()
        ->sortBy(fn (string $qid) => SnapshotWriter::number($qid))->values()->all();
    $queries = sitelinksQueries();

    expect(count($qids))->toBeGreaterThan(CatalogueFetcher::LOOKUP_BATCH)
        ->and($queries)->toBe(array_map(SitelinkCounts::query(...), array_chunk($qids, CatalogueFetcher::LOOKUP_BATCH)))
        ->and($queries)->toHaveCount((int) ceil(count($qids) / CatalogueFetcher::LOOKUP_BATCH))
        // They are the last requests of the run.
        ->and(collect(catalogueFetchRequests())->take(-count($queries))->map(fn (Request $r) => (string) $r['query'])->values()->all())->toBe($queries)
        ->and($state['sent'])->toBe(count(catalogueFetchRequests()));
});

it('writes 0 for a QID the sitelinks query does not return, and reports it', function () {
    fakeCatalogueWikidata(sitelinks: ['Q11571' => null, 'Q152286' => null]);

    $output = runCatalogueFetch();

    expect(fetchedRow('people', 'Q11571')['sitelinks'])->toBe(0)
        ->and(collect(fetchedCandidates())->firstWhere('qid', 'Q152286')['sitelinks'])->toBe(0)
        ->and($output)->toContain('Skipped sitelinks of Q11571: not returned, written as 0')
        ->toContain('Skipped sitelinks of Q152286: not returned, written as 0')
        ->not->toContain('sitelinks of Q10520');
});

/**
 * A small committed snapshot for --sitelinks-only, written by hand: bytes a re-encoding would change, a count to
 * add, one to replace, a null one, an empty file, a file without a final newline, no editions.jsonl and a fact file.
 *
 * @return array<string, string> the files' contents by name, sorted
 */
function committedEntityFiles(): array
{
    return [
        'clubs.jsonl' => '{"qid":"Q8682","name":"Real Madrid","nation":null,"city":null,"founded_year":1902,"stadiums":[{"stadium":"Q9","from_year":1947,"to_year":null}]}'."\n",
        'competitions.jsonl' => '{"qid":"Q9448","name":"Premier League","type":"league","nation":null}',
        'national_teams.jsonl' => '',
        'nations.jsonl' => '{"qid":"Q16","name":"Canada","fifa_code":"CAN","confederation":"CONCACAF"}'."\n"
            .'{"qid": "Q17", "name": "Japán \/ Nippon", "area": 1.50,"sitelinks":7}'."\n",
        'people.jsonl' => '{"qid":"Q615","name":"Lionel Messi","born":"1987-06-24","nation":null,"position":"forward","spells":[{"team":"Q8682","start":"2004","end":null,"loan":false,"league_apps":null,"league_goals":null,"ref":"x","retrieved":"2026-01-01"}],"sitelinks":null}'."\n"
            .'{"qid":"Q11571","name":"Cristiano Ronaldo","born":null,"nation":null,"position":null,"spells":[],"sitelinks":228}'."\n",
        'stadiums.jsonl' => '{"qid":"Q9","name":"Estádio","nation":"Q16","city":null,"capacity":null,"opened_year":null}'."\n",
        'team_names.jsonl' => '{"team":"Q16","name":"Canada","from":null,"to":null,"ref":"r","retrieved":"2026-01-01"}'."\n",
    ];
}

/** @param  array<string, string>  $files  the contents by name */
function putSnapshotFiles(string $dir, array $files): void
{
    File::ensureDirectoryExists($dir);
    foreach ($files as $name => $content) {
        File::put("{$dir}/{$name}", $content);
    }
}

/**
 * The four required files of a snapshot with $count nations (Q1 up, written in reverse) and nothing else.
 *
 * @return array<string, string> sorted by name
 */
function manyNationFiles(int $count): array
{
    $lines = array_map(fn (int $n) => "{\"qid\":\"Q{$n}\",\"name\":\"Nation {$n}\",\"fifa_code\":null,\"confederation\":null}\n", range($count, 1));

    return ['clubs.jsonl' => '', 'nations.jsonl' => implode('', $lines), 'people.jsonl' => '', 'stadiums.jsonl' => ''];
}

it('rewrites only the sitelinks of the committed entity files with --sitelinks-only, as the last key of each line', function () {
    $files = committedEntityFiles();
    putSnapshotFiles($this->out, $files);
    fakeCatalogueWikidata(sitelinks: ['Q9' => 12, 'Q16' => 150, 'Q17' => 7, 'Q615' => 230, 'Q8682' => 190, 'Q9448' => 0, 'Q11571' => null]);

    $output = runCatalogueFetch(['--sitelinks-only' => true]);

    $expected = [
        ...$files,
        'clubs.jsonl' => str_replace("}]}\n", "}],\"sitelinks\":190}\n", $files['clubs.jsonl']),
        'competitions.jsonl' => str_replace('"nation":null}', '"nation":null,"sitelinks":0}', $files['competitions.jsonl']),
        'nations.jsonl' => str_replace('"CONCACAF"}', '"CONCACAF","sitelinks":150}', $files['nations.jsonl']),
        'people.jsonl' => str_replace(['"sitelinks":null}', '"sitelinks":228}'], ['"sitelinks":230}', '"sitelinks":0}'], $files['people.jsonl']),
        'stadiums.jsonl' => str_replace('"opened_year":null}', '"opened_year":null,"sitelinks":12}', $files['stadiums.jsonl']),
    ];
    $dir = "{$this->runs}/20261201-100000/wikidata";
    expect(fetchedFiles($this->out))->toBe($expected)
        // One request: the QIDs of the entity files, sorted; nothing else is asked of Wikidata.
        ->and(sitelinksQueries())->toBe([SitelinkCounts::query(['Q9', 'Q16', 'Q17', 'Q615', 'Q8682', 'Q9448', 'Q11571'])])
        ->and(catalogueFetchRequests())->toHaveCount(1)
        ->and($output)->toContain('Skipped sitelinks of Q11571: not returned, written as 0')
        ->not->toContain('sitelinks of Q9448')
        ->toContain('phase: sitelinks')
        // The answer is saved as in a full run; there are no items and no candidates to keep.
        ->and(savedAnswers($dir))->toHaveCount(1)
        ->and(File::exists("{$dir}/run.json"))->toBeTrue()
        ->and(File::exists("{$dir}/candidates.jsonl"))->toBeFalse();
});

it('gives the files of a full fetch back byte for byte when --sitelinks-only runs over them without their counts', function () {
    fakeCatalogueWikidata(sitelinks: ['Q615' => 228, 'Q7156' => 155]);
    runCatalogueFetch();
    $full = fetchedFiles($this->out);
    foreach (SITELINK_FILES as $file) {
        File::put("{$this->out}/{$file}.jsonl", (string) preg_replace('/,"sitelinks":\d+\}$/m', '}', $full["{$file}.jsonl"]));
    }
    expect(fetchedFiles($this->out))->not->toBe($full)
        ->and(File::get("{$this->out}/people.jsonl"))->not->toContain('"sitelinks"');

    Carbon::setTestNow('2026-12-09 12:00:00');
    runCatalogueFetch(['--sitelinks-only' => true]);

    expect(fetchedFiles($this->out))->toBe($full)
        ->and(CatalogueSnapshot::load($this->out)->errors())->toBe([]);
});

it('writes nothing when a query of --sitelinks-only fails, and continues the run with --resume', function () {
    $files = manyNationFiles(250);
    putSnapshotFiles($this->out, $files);
    $state = trackWikidata(1);
    fakeCatalogueWikidata();
    $qids = array_map(fn (int $n) => "Q{$n}", range(1, 250));

    $exit = Artisan::call('catalogue:fetch', ['--path' => $this->out, '--sitelinks-only' => true]);
    $output = Artisan::output();

    $dir = "{$this->runs}/20261201-100000/wikidata";
    expect($exit)->toBe(1)
        ->and($output)->toContain('Nothing written: HTTP request returned status code 500')
        ->toContain("Continue it with: php artisan catalogue:fetch --sitelinks-only --resume={$dir} --path={$this->out}")
        ->and(fetchedFiles($this->out))->toBe($files)
        ->and(savedAnswers($dir))->toHaveCount(1);

    $state['sent'] = 0;
    $state['failAfter'] = null;
    $sent = count(sitelinksQueries());
    Carbon::setTestNow('2026-12-09 12:00:00');
    $exit = Artisan::call('catalogue:fetch', ['--path' => $this->out, '--sitelinks-only' => true, '--resume' => $dir]);
    $output = Artisan::output();

    expect($exit)->toBe(0, $output)
        ->and($output)->toContain("Resuming {$dir}: 1 saved answers are reused")
        // LOOKUP_BATCH QIDs a query: the first was saved, the other two are asked for.
        ->and(array_slice(sitelinksQueries(), $sent))->toBe(array_map(SitelinkCounts::query(...), array_slice(array_chunk($qids, CatalogueFetcher::LOOKUP_BATCH), 1)))
        ->and($state['sent'])->toBe(2)
        ->and(File::get("{$this->out}/nations.jsonl"))->toBe(str_replace('"confederation":null}', '"confederation":null,"sitelinks":40}', $files['nations.jsonl']))
        ->and(File::directories($this->runs))->toHaveCount(1);
});

it('waits for a throttled query of --sitelinks-only as long as a full fetch does', function () {
    putSnapshotFiles($this->out, manyNationFiles(2));
    $state = new ArrayObject(['sent' => 0]);
    Http::fake(function () use ($state) {
        $state['sent'] = $state['sent'] + 1;

        // 120 s is over what the content tools wait.
        return $state['sent'] === 1 ? Http::response('Too Many Requests', 429, ['Retry-After' => '120']) : null;
    });
    fakeCatalogueWikidata();

    runCatalogueFetch(['--sitelinks-only' => true]);

    expect($state['sent'])->toBe(2)
        ->and(File::get("{$this->out}/nations.jsonl"))->toContain('"sitelinks":40}');
    Sleep::assertSlept(fn ($duration) => (int) $duration->totalSeconds === 120, 1);
});

it('refuses --sitelinks-only for another source and with --record, before any request', function (array $options, string $line) {
    putSnapshotFiles($this->out, committedEntityFiles());
    Http::fake();

    $exit = Artisan::call('catalogue:fetch', ['--path' => $this->out, '--sitelinks-only' => true, ...$options]);

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain($line)
        ->and(fetchedFiles($this->out))->toBe(committedEntityFiles())
        ->and(File::exists($this->runs))->toBeFalse();
    Http::assertNothingSent();
})->with([
    'openfootball' => [['--source' => 'openfootball'], '--sitelinks-only works with --source=wikidata only.'],
    'martj42' => [['--source' => 'martj42'], '--sitelinks-only works with --source=wikidata only.'],
    'record' => [['--record' => '/nonexistent/record'], '--record does not go with --sitelinks-only.'],
]);

it('refuses committed files --sitelinks-only cannot rewrite line by line, before any request', function (string $name, ?string $content, string $line) {
    $files = committedEntityFiles();
    putSnapshotFiles($this->out, $files);
    $content === null ? File::delete("{$this->out}/{$name}") : File::put("{$this->out}/{$name}", $content);
    $before = fetchedFiles($this->out);
    Http::fake();

    $exit = Artisan::call('catalogue:fetch', ['--path' => $this->out, '--sitelinks-only' => true]);

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('Nothing written: ')->toContain($line)
        ->and(fetchedFiles($this->out))->toBe($before);
    Http::assertNothingSent();
})->with([
    'a required file missing' => ['people.jsonl', null, 'people.jsonl: missing'],
    'sitelinks not the last key' => ['nations.jsonl', "{\"qid\":\"Q16\",\"sitelinks\":3,\"name\":\"Canada\"}\n", 'nations.jsonl line 1: sitelinks is not the last key, a whole number or null'],
    'an empty line' => ['stadiums.jsonl', "{\"qid\":\"Q9\"}\n\n", 'stadiums.jsonl line 2: not a JSON object with a qid'],
]);
