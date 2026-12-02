<?php

use App\Catalogue\Fetch\Github\Martj42Fetcher;
use App\Catalogue\Fetch\Github\OpenfootballFetcher;
use App\Catalogue\Fetch\GithubFiles;
use App\Content\Drafting\DatasetFetcher;
use App\Content\Drafting\Datasets;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * Shared by OpenfootballFetchTest and Martj42FetchTest (and the GitHub arms of CatalogueFetchTest): the committed-format
 * Wikidata snapshot the GitHub fetches resolve against (tests/Fixtures/catalogue/github-fetch, README.md there), the
 * recorded GitHub files (tests/Fixtures/catalogue/openfootball and martj42) behind Http::fake(), and a file list
 * narrowed to them through the fetchers' second constructor argument.
 */

const GITHUB_FETCH_SNAPSHOT = __DIR__.'/../../Fixtures/catalogue/github-fetch';

const GITHUB_FETCH_FIXTURES = __DIR__.'/../../Fixtures/catalogue';

/** Every openfootball file the fixtures hold, as `repo` => paths. */
const OPENFOOTBALL_FIXTURE_FILES = [
    'openfootball/football.json' => ['2015-16/en.1.json', '2015-16/uefa.cl.json'],
    'openfootball/worldcup.json' => ['2022/worldcup-full.json', '1954/worldcup-full.json'],
    'openfootball/worldcup' => ['more/2022_squads.txt', 'more/1954_squads.txt'],
    'openfootball/england' => ['2009-10/1-premierleague.txt'],
    'openfootball/euro' => ['1984--france/euro.txt'],
];

/**
 * A fresh output directory with the committed-format snapshot, a runs directory with the Wikidata run's candidates.jsonl,
 * and the config the fetch reads. Sets $this->out, $this->runs and $this->requested (the GitHub URLs asked for).
 */
function githubFetchSetUp(): void
{
    $test = test();
    $test->out = storage_path('framework/testing/github-fetch-'.Str::random(10));
    $test->runs = storage_path('framework/testing/github-fetch-runs-'.Str::random(10));
    $test->unrecorded = new ArrayObject;
    File::copyDirectory(GITHUB_FETCH_SNAPSHOT, $test->out);
    File::delete($test->out.'/README.md');
    File::ensureDirectoryExists($test->runs.'/20261130-120000/wikidata');
    File::move($test->out.'/candidates.jsonl', $test->runs.'/20261130-120000/wikidata/candidates.jsonl');
    config(['catalogue.runs_path' => $test->runs, 'content.contact_email' => '']);
    Carbon::setTestNow('2026-12-02 10:00:00');
}

function githubFetchTearDown(): void
{
    File::deleteDirectory(test()->out);
    File::deleteDirectory(test()->runs);
    Carbon::setTestNow();
}

/**
 * Serves the recorded files of the openfootball and martj42 fixtures for their pinned raw URLs. $edits maps
 * "<repo>/<path>" to a function that gets the recorded text and returns the text to serve. A URL that is not a pinned
 * raw URL of a recorded file is answered 404 and listed in $this->unrecorded.
 *
 * @param  array<string, Closure(string): string>  $edits
 */
function fakeGithub(array $edits = []): void
{
    $unrecorded = test()->unrecorded;
    freshHttp();

    Http::fake(function (Request $request) use ($edits, $unrecorded) {
        if (preg_match('~^https://raw\.githubusercontent\.com/([^/]+/[^/]+)/([^/]+)/(.+)$~', $request->url(), $match) !== 1
            || (Datasets::SHAS[$match[1]] ?? null) !== $match[2]) {
            $unrecorded[] = $request->url();

            return Http::response('', 404);
        }
        [, $repo, , $path] = $match;
        $file = match (true) {
            $repo === Datasets::MARTJ42 => GITHUB_FETCH_FIXTURES.'/martj42/'.$path,
            str_starts_with($repo, 'openfootball/') => GITHUB_FETCH_FIXTURES.'/openfootball/'.mb_substr($repo, 12).'/'.$path,
            default => null,
        };
        if ($file === null || ! is_file($file)) {
            $unrecorded[] = $request->url();

            return Http::response('', 404);
        }
        $text = (string) file_get_contents($file);
        if (isset($edits["$repo/$path"])) {
            $text = $edits["$repo/$path"]($text);
        }

        return Http::response($text);
    });
}

/** Every GitHub request answered with HTTP $status. */
function fakeGithubStatus(int $status): void
{
    freshHttp();
    Http::fake(['*' => Http::response('', $status)]);
}

/** A new HTTP client factory without the stubs of an earlier fake (the first matching stub wins). */
function freshHttp(): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
}

/**
 * The openfootball file list narrowed to some of the fixture files (and any other entry of GithubFiles::openfootball()
 * by its repo and path, such as the in-progress 2026-27 file the fixtures do not hold).
 *
 * @param  array<string, list<string>>  $only  repo => paths, default OPENFOOTBALL_FIXTURE_FILES
 * @return list<array{repo: string, path: string, competition: string, season: string, kind: string, in_progress: bool}>
 */
function openfootballList(array $only = OPENFOOTBALL_FIXTURE_FILES): array
{
    $list = [];
    foreach (GithubFiles::openfootball() as $file) {
        if (in_array($file['path'], $only[$file['repo']] ?? [], true)) {
            $list[] = $file;
        }
    }

    return $list;
}

/** Makes `catalogue:fetch --source=openfootball` read only the given files. */
function useOpenfootballList(array $list): void
{
    app()->bind(OpenfootballFetcher::class, fn ($app) => new OpenfootballFetcher($app->make(DatasetFetcher::class), $list));
}

/** Makes `catalogue:fetch --source=martj42` read only the given files (default all four). */
function useMartj42List(?array $list = null): void
{
    $list ??= GithubFiles::martj42();
    app()->bind(Martj42Fetcher::class, fn ($app) => new Martj42Fetcher($app->make(DatasetFetcher::class), $list));
}

/** @return array{int, string} the exit code and the output of catalogue:fetch --source=<source> into $this->out */
function runGithubFetch(string $source, array $options = []): array
{
    $status = Artisan::call('catalogue:fetch', ['--source' => $source, '--path' => test()->out, ...$options]);

    return [$status, Artisan::output()];
}

/** @return list<array<string, mixed>> the rows of a snapshot file of $this->out ("openfootball/goals", "review") */
function snapshotRows(string $file): array
{
    $path = test()->out."/{$file}.jsonl";
    if (! is_file($path)) {
        return [];
    }

    return array_values(array_map(
        fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
        array_filter(explode("\n", (string) file_get_contents($path)), fn (string $line) => $line !== ''),
    ));
}

/** @return array<string, string> every file under $this->out by its relative path, with its content */
function snapshotContents(): array
{
    $files = [];
    foreach (File::allFiles(test()->out) as $file) {
        $files[$file->getRelativePathname()] = (string) file_get_contents($file->getPathname());
    }
    ksort($files);

    return $files;
}

/** @return list<string> the raw files under the run directory of $source, relative to it */
function rawFilesOf(string $source): array
{
    $dirs = File::directories(test()->runs);
    $found = [];
    foreach ($dirs as $dir) {
        if (is_dir("$dir/$source")) {
            foreach (File::allFiles("$dir/$source") as $file) {
                $found[] = $file->getRelativePathname();
            }
        }
    }
    sort($found);

    return $found;
}

/** @return list<string> the GitHub URLs requested */
function githubRequests(): array
{
    return collect(Http::recorded())->map(fn (array $pair) => $pair[0]->url())->values()->all();
}

/** Replaces the first occurrences of $from in the served text: `edit('"Arsenal FC"', '"Arsenal"')`. */
function replaceText(string $from, string $to, ?int $limit = null): Closure
{
    return fn (string $text): string => $limit === null ? str_replace($from, $to, $text) : (string) preg_replace('/'.preg_quote($from, '/').'/', $to, $text, $limit);
}
