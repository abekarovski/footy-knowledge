<?php

namespace App\Console\Commands;

use App\Catalogue\CatalogueSnapshot;
use App\Catalogue\Fetch\CatalogueFetcher;
use App\Catalogue\Fetch\FetchRun;
use App\Catalogue\Fetch\Github\GithubSourceFetcher;
use App\Catalogue\Fetch\Github\Martj42Fetcher;
use App\Catalogue\Fetch\Github\OpenfootballFetcher;
use App\Catalogue\Fetch\ItemStore;
use App\Catalogue\Fetch\SnapshotWriter;
use App\Catalogue\JsonLines;
use App\Content\Wikidata\RawAnswers;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

/**
 * Fetches the catalogue snapshot (database/catalogue) from one source, on a developer machine only: servers never call
 * a source, they load the committed snapshot with catalogue:sync. Only the sources of config('catalogue.sources')
 * (wikidata, openfootball, martj42: CC0) can be fetched; any other --source (football-data, transfermarkt, ...) is
 * refused before a request is made.
 *
 * --source=openfootball and --source=martj42 read their files at the commits pinned in Datasets::SHAS one at a time
 * (raw copies under config('catalogue.runs_path')/<Ymd-His>/<source>/), resolve every name against the committed
 * Wikidata files in --path (Github\\NameResolution), run the reference checks and only then write the source's files
 * (openfootball/ or martj42/), the resolved national team candidates in people.jsonl and names.jsonl, and the source's own
 * lines of review.jsonl. A failed check prints its lines, exits non-zero and writes no file. Run order: wikidata, then
 * openfootball, then martj42.
 *
 * --source=wikidata (the default) writes the Wikidata files (SnapshotWriter::SOURCES), replaced only when the whole
 * fetch succeeded, then prints what was left out and why (skipped items, the editions that fail the edition rule, the
 * P31 classes of skipped teams, the spells at national teams that are no senior team, the positions that map to no
 * group, the dropped FIFA codes and the nations without a confederation, so TeamClassifier and PositionResolver grow
 * in review) and a table of every written file with its row count and byte size. The raw data of the run goes under
 * config('catalogue.runs_path')/<Ymd-His>/wikidata/, never into the catalogue directory: every answer of Wikidata is
 * saved there as it arrives (answers/, WikidataClient with RawAnswers), so a run that fails keeps what it fetched; the
 * items' revisions (items.json), the queries (queries.json) and the candidates (candidates.jsonl) follow when the fetch
 * succeeded. The command prints one line per phase and batch (time since the start, requests, memory) while it runs.
 * --resume=<run directory> continues a run: the answers saved there are read instead of asked for again, only the
 * missing requests go to Wikidata, and the snapshot is the one a run without a failure would have written. --record=<dir>
 * writes the trimmed answers of the run as test fixtures (tests/Fixtures/catalogue/wikidata): entities.json and
 * sparql-queries.json.
 *
 * --sitelinks-only (with --source=wikidata) fetches only the sitelink counts: of every item of the committed entity
 * files in --path (CatalogueSnapshot::FILES) and of the content pack's entities.json, and writes only sitelinks.jsonl.
 * Its answers are saved to a run directory too, so --resume continues it (give --sitelinks-only again).
 */
#[Signature('catalogue:fetch
    {--source=wikidata : The source to fetch: wikidata, openfootball or martj42}
    {--min-sitelinks=30 : Only footballers with at least this many Wikidata sitelinks}
    {--path= : Directory to write the .jsonl files to (default: config content.catalogue_path)}
    {--sitelinks-only : Fetch only the sitelink counts of the committed entity files and the pack, write only sitelinks.jsonl (--source=wikidata)}
    {--record= : Directory to write the trimmed answers of the run to, as test fixtures}
    {--resume= : Continue the run in this directory (a failed run prints it): its saved answers are reused, only the missing requests are made}')]
#[Description('Fetch the catalogue snapshot (database/catalogue) from an allowed source; local only')]
class CatalogueFetch extends Command
{
    /**
     * PHP memory limit of the fetch: it keeps every item it read (trimmed, about 50 KB a footballer) until the files
     * are written, more than the 512 MB of the image's php.ini (2026-11-29: ran out there at about 6,700 items).
     */
    public const string MEMORY_LIMIT = '3G';

    /**
     * What a successful run adds to its answers (every answer of Wikidata is in answers/ already, written as it
     * arrived): queries.json (the answer file of every SPARQL query, by its name without the extension), items.json (QID
     * to lastrevid of every item read) and candidates.jsonl (the national team player candidates: the people.jsonl
     * keys plus `names`).
     *
     * @param  array{queries: list<string>, items: ItemStore, candidates: list<array<string, mixed>>}  $raw
     */
    public static function writeRun(string $dir, array $raw): void
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        File::ensureDirectoryExists($dir);
        $queries = [];
        foreach ($raw['queries'] as $query) {
            $queries[RawAnswers::key('sparql', $query)] = $query;
        }
        File::put("{$dir}/queries.json", json_encode($queries, $flags | JSON_PRETTY_PRINT));
        File::put("{$dir}/items.json", json_encode($raw['items']->revisions(), $flags | JSON_PRETTY_PRINT));
        $candidates = fopen("{$dir}/candidates.jsonl", 'wb');
        if ($candidates === false) {
            throw new RuntimeException("Could not write {$dir}/candidates.jsonl");
        }
        foreach ($raw['candidates'] as $row) {
            fwrite($candidates, json_encode($row, $flags)."\n");
        }
        fclose($candidates);
    }

    /**
     * The trimmed answers of a run as test fixtures: entities.json (one trimmed entity per line, by QID number) and
     * sparql-queries.json (every query text with its rows, read from the run's saved answers).
     *
     * @param  array{queries: list<string>, items: ItemStore, candidates: list<array<string, mixed>>}  $raw
     */
    public static function record(string $dir, array $raw, RawAnswers $answers): void
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        File::ensureDirectoryExists($dir);
        $qids = array_values(array_filter($raw['items']->qids(), fn (string $qid) => $raw['items']->get($qid) !== null));
        usort($qids, fn (string $a, string $b) => SnapshotWriter::number($a) <=> SnapshotWriter::number($b));
        $entities = fopen("{$dir}/entities.json", 'wb');
        if ($entities === false) {
            throw new RuntimeException("Could not write {$dir}/entities.json");
        }
        fwrite($entities, "{\n");
        foreach ($qids as $i => $qid) {
            fwrite($entities, ($i > 0 ? ",\n" : '').json_encode($qid, $flags).': '.json_encode($raw['items']->get($qid), $flags));
        }
        fwrite($entities, "\n}\n");
        fclose($entities);
        $queries = [];
        foreach ($raw['queries'] as $query) {
            $body = $answers->get(RawAnswers::key('sparql', $query));
            $decoded = $body === null ? null : json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            $queries[$query] = is_array($decoded) ? $decoded['results']['bindings'] ?? [] : [];
        }
        File::put("{$dir}/sparql-queries.json", json_encode($queries, $flags | JSON_PRETTY_PRINT)."\n");
    }

    /**
     * The run directory a --resume value names: the value itself, its `wikidata` folder, or either under
     * config('catalogue.runs_path') (the printed directory, the Ymd-His name), the first that holds saved answers.
     *
     * @throws RuntimeException when none does
     */
    public static function resumeDir(string $value): string
    {
        $runs = mb_rtrim((string) config('catalogue.runs_path'), '/');
        $tried = [];
        foreach ([$value, "{$value}/wikidata", "{$runs}/{$value}", "{$runs}/{$value}/wikidata"] as $dir) {
            $dir = mb_rtrim($dir, '/');
            if (is_dir($dir.'/'.RawAnswers::FOLDER)) {
                return $dir;
            }
            $tried[] = $dir;
        }

        throw new RuntimeException('--resume: no run directory with saved answers ('.RawAnswers::FOLDER.'/) at '.implode(', ', $tried).'.');
    }

    public function handle(CatalogueFetcher $fetcher, SnapshotWriter $writer): int
    {
        if (! app()->environment('local', 'testing')) {
            $this->error('catalogue:fetch runs only locally (APP_ENV local); servers load the committed snapshot with catalogue:sync.');

            return self::FAILURE;
        }

        $source = (string) $this->option('source');
        $allowed = array_keys((array) config('catalogue.sources'));
        if (! in_array($source, $allowed, true)) {
            $this->error("\"{$source}\" is not an allowed source: only ".implode(', ', $allowed).' (CC0) can be fetched. See config/catalogue.php.');

            return self::FAILURE;
        }
        $sitelinksOnly = (bool) $this->option('sitelinks-only');
        if ($sitelinksOnly && $source !== 'wikidata') {
            $this->error('--sitelinks-only is an option of --source=wikidata only.');

            return self::FAILURE;
        }
        if ($sitelinksOnly && (string) $this->option('record') !== '') {
            $this->error('--record records a whole fetch, not a --sitelinks-only run.');

            return self::FAILURE;
        }
        if ($source !== 'wikidata') {
            if ((string) $this->option('resume') !== '') {
                $this->error('--resume continues a --source=wikidata run only.');

                return self::FAILURE;
            }

            return $this->fetchGithub($source, (string) ($this->option('path') ?: config('content.catalogue_path')), $writer);
        }

        $min = (string) $this->option('min-sitelinks');
        if (! ctype_digit($min) || (int) $min < 1) {
            $this->error("--min-sitelinks must be a positive whole number, \"{$min}\" given.");

            return self::FAILURE;
        }
        $path = (string) ($this->option('path') ?: config('content.catalogue_path'));
        ini_set('memory_limit', self::MEMORY_LIMIT);

        $resume = (string) $this->option('resume');
        $runDir = mb_rtrim((string) config('catalogue.runs_path'), '/').'/'.Carbon::now()->format('Ymd-His').'/wikidata';
        $run = null;
        try {
            if ($resume !== '') {
                $runDir = self::resumeDir($resume);
            }
            $counted = $sitelinksOnly ? self::committedQids($path, (string) config('content.path')) : [];
            $run = new FetchRun($runDir, $resume !== '', fn (string $line) => $this->line($line));
            $this->line($resume !== ''
                ? "Resuming {$runDir}: {$run->answers->count()} saved answers are reused, only missing requests go to Wikidata."
                : "Run directory {$runDir}: every answer is saved there as it arrives; continue a failed run with --resume={$runDir}");
            if ($sitelinksOnly) {
                $rows = $fetcher->fetchSitelinks($counted, $run);
                $run->say('writing sitelinks.jsonl');
                $written = $writer->write($path, ['sitelinks' => $rows]);
                $this->newLine();
                $this->sitelinksMissing(count($counted) - count($rows));
                $this->summary($written, $path, $runDir);

                return self::SUCCESS;
            }
            $result = $fetcher->fetch((int) $min, (string) config('content.path'), $path, $run);
            $run->say('writing the raw run and the snapshot');
            self::writeRun($runDir, $result['raw']);
            if (($record = (string) $this->option('record')) !== '') {
                self::record($record, $result['raw'], $run->answers);
            }
            $written = $writer->write($path, $result['snapshot']);
        } catch (RuntimeException|HttpClientException|JsonException $e) {
            // One line: a RequestException message spans several (status line, then the response body).
            $this->error('Nothing written: '.Str::squish($e->getMessage()));
            // A run that fails after many minutes keeps every answer it had fetched.
            if ($run !== null && $run->answers->count() > 0) {
                $this->line("Raw answers gathered before the failure: {$runDir}");
                $this->line('Continue it with: php artisan catalogue:fetch'.($sitelinksOnly ? ' --sitelinks-only' : '')." --resume={$runDir}"
                    .(! $sitelinksOnly && $min !== '30' ? " --min-sitelinks={$min}" : '').($this->option('path') ? ' --path='.$this->option('path') : ''));
            }

            return self::FAILURE;
        }

        $report = $result['report'];
        foreach ($report['skipped'] as $line) {
            $this->line("Skipped {$line}");
        }
        if ($report['classes'] !== []) {
            $this->newLine();
            $this->info('P31 classes of skipped teams (extend TeamClassifier in review):');
            $this->table(['QID', 'Label', 'Teams'], array_map(fn (array $row) => [$row['qid'], $row['label'] ?? '', $row['count']], $report['classes']));
        }
        if ($report['non_senior'] !== []) {
            $this->newLine();
            $this->info('National teams that are no senior team (P2094 is not men\'s or women\'s association football): their P54 statements give no spell:');
            $this->table(['QID', 'Label', 'P54 statements'], array_map(fn (array $row) => [$row['qid'], $row['label'] ?? '', $row['spells']], $report['non_senior']));
        }
        if ($report['positions'] !== []) {
            $this->newLine();
            $this->info('Positions (P413) that map to no group:');
            $this->table(['QID', 'Label', 'People'], array_map(fn (array $row) => [$row['qid'], $row['label'] ?? '', $row['count']], $report['positions']));
        }
        foreach ($report['codes'] as $line) {
            $this->warn("FIFA code dropped: {$line}");
        }
        foreach ($report['confederations'] as $line) {
            $this->line("No confederation: {$line}");
        }
        $this->newLine();
        $this->info(count($report['editions']).' items of the competitions\' editions left out (listed above as "Skipped edition").');
        $this->info("{$report['candidates']} national team player candidates in the run's candidates.jsonl; only the ones a committed openfootball or martj42 file references are in people.jsonl.");
        $this->info('league_apps and league_goals (P1350, P1351) are league only on a club spell (the league\'s totals); on a national team spell they are the caps and international goals.');
        $this->sitelinksMissing($report['sitelinks_missing']);
        $this->newLine();
        $this->summary($written, $path, $runDir);

        return self::SUCCESS;
    }

    /**
     * The items of a --sitelinks-only fetch: the QIDs of the committed entity files of $path (CatalogueSnapshot::FILES,
     * the ones that are there) and of the content pack's entities.json, each once.
     *
     * @return list<string>
     *
     * @throws RuntimeException when the entity files hold no item or the pack's entities.json is unreadable
     * @throws JsonException on a line that is not JSON
     */
    private static function committedQids(string $path, string $packDir): array
    {
        $qids = [];
        foreach (array_keys(CatalogueSnapshot::FILES) as $file) {
            $name = mb_rtrim($path, '/')."/{$file}.jsonl";
            if (! is_file($name)) {
                continue;
            }
            foreach (JsonLines::read($name) as $row) {
                $qid = $row['qid'] ?? null;
                if (is_string($qid) && preg_match('/^Q[1-9]\d*$/', $qid) === 1) {
                    $qids[$qid] = true;
                }
            }
        }
        if ($qids === []) {
            throw new RuntimeException("no entity in the catalogue files of {$path}: run catalogue:fetch --source=wikidata first.");
        }

        return array_keys($qids + CatalogueFetcher::packEntities($packDir));
    }

    private function sitelinksMissing(int $count): void
    {
        $this->info($count.' '.Str::plural('item', $count).' got no sitelink count from Wikidata: no row in sitelinks.jsonl.');
    }

    /**
     * The end of a successful run: a table with the row count and byte size of every written file, where it all went.
     *
     * @param  array<string, array{rows: int, bytes: int}>  $written
     */
    private function summary(array $written, string $path, string $runDir): void
    {
        $this->table(['File', 'Rows', 'Bytes'], array_map(fn (string $file, array $size) => [$file, $size['rows'], $size['bytes']], array_keys($written), array_values($written)));
        $this->info('Written to '.$path.'; raw data of the run in '.$runDir);
        $this->line(sprintf('Peak memory: %d MB', intdiv(memory_get_peak_usage(true), 1024 * 1024)));
    }

    /**
     * The GitHub sources: fetch, print the report and the checks, write only when every check passed, print the row
     * and byte table.
     */
    private function fetchGithub(string $source, string $path, SnapshotWriter $writer): int
    {
        ini_set('memory_limit', self::MEMORY_LIMIT);
        $runDir = mb_rtrim((string) config('catalogue.runs_path'), '/').'/'.Carbon::now()->format('Ymd-His').'/'.$source;
        /** @var GithubSourceFetcher $fetcher */
        $fetcher = app($source === 'openfootball' ? OpenfootballFetcher::class : Martj42Fetcher::class);

        try {
            $result = $fetcher->fetch($path, $runDir);
        } catch (RuntimeException $e) {
            $this->error('Nothing written: '.Str::squish($e->getMessage()));

            return self::FAILURE;
        }

        foreach ($result->lines as $line) {
            $this->line($line);
        }
        $this->newLine();
        foreach ($result->checks as $check) {
            foreach ($check->lines as $line) {
                $check->passed ? $this->line($line) : $this->warn($line);
            }
        }
        if (! $result->passed()) {
            $this->error('Nothing written: a reference check failed.');

            return self::FAILURE;
        }

        try {
            $written = $writer->write($path, $result->files);
        } catch (RuntimeException $e) {
            $this->error('Nothing written: '.Str::squish($e->getMessage()));

            return self::FAILURE;
        }

        $this->newLine();
        $this->summary($written, $path, $runDir);

        return self::SUCCESS;
    }
}
