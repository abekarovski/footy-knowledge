<?php

namespace App\Console\Commands;

use App\Catalogue\Fetch\CatalogueFetcher;
use App\Catalogue\Fetch\SnapshotWriter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

/**
 * Fetches the catalogue snapshot (database/catalogue) from Wikidata, on a developer machine only: servers never call
 * Wikidata, they load the committed snapshot with catalogue:sync. The four files are replaced only when the whole
 * fetch succeeded. The report lists what was left out and why, the P31 classes of skipped teams, the positions that
 * map to no group, the dropped FIFA codes and the nations without a confederation, so TeamClassifier and
 * PositionResolver grow in review.
 */
#[Signature('catalogue:fetch
    {--min-sitelinks=30 : Only footballers with at least this many Wikidata sitelinks}
    {--path= : Directory to write the four .jsonl files to (default: config content.catalogue_path)}')]
#[Description('Fetch the catalogue snapshot (database/catalogue) from Wikidata; local only')]
class CatalogueFetch extends Command
{
    /**
     * PHP memory limit of the fetch: it keeps every item it read (trimmed, about 50 KB a footballer) until the files
     * are written, more than the 512 MB of the image's php.ini (2026-11-29: ran out there at about 6,700 items).
     */
    public const string MEMORY_LIMIT = '3G';

    public function handle(CatalogueFetcher $fetcher, SnapshotWriter $writer): int
    {
        if (! app()->environment('local', 'testing')) {
            $this->error('catalogue:fetch runs only locally (APP_ENV local); servers load the committed snapshot with catalogue:sync.');

            return self::FAILURE;
        }

        $min = (string) $this->option('min-sitelinks');
        if (! ctype_digit($min) || (int) $min < 1) {
            $this->error("--min-sitelinks must be a positive whole number, \"{$min}\" given.");

            return self::FAILURE;
        }
        $path = (string) ($this->option('path') ?: config('content.catalogue_path'));
        ini_set('memory_limit', self::MEMORY_LIMIT);

        try {
            $result = $fetcher->fetch((int) $min, (string) config('content.path'));
            $writer->write($path, $result['snapshot']);
        } catch (RuntimeException|HttpClientException|JsonException $e) {
            // One line: a RequestException message spans several (status line, then the response body).
            $this->error('Nothing written: '.Str::squish($e->getMessage()));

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
        $counts = $report['counts'];
        $this->info("{$counts['nations']} nations, {$counts['stadiums']} stadiums, {$counts['clubs']} clubs, {$counts['people']} people written to {$path}");
        $this->line(sprintf('Peak memory: %d MB', intdiv(memory_get_peak_usage(true), 1024 * 1024)));

        return self::SUCCESS;
    }
}
