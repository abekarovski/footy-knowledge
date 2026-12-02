<?php

namespace App\Catalogue\Fetch\Github;

use App\Content\Drafting\DatasetFetcher;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * What the openfootball and martj42 fetches share: files downloaded one at a time through DatasetFetcher at the
 * commit pinned in Datasets::SHAS and copied raw into the run directory (never the catalogue directory), the
 * resolution report and the files a fetch hands to SnapshotWriter besides its own.
 *
 * `$list` narrows the files to fetch (tests pass the recorded fixtures); null is every file of GithubFiles.
 */
abstract class GithubSourceFetcher
{
    /**
     * @param  list<array{repo: string, path: string, competition: string|null, season: string|null, kind: string, in_progress: bool}>|null  $list
     */
    public function __construct(protected readonly DatasetFetcher $dataset, protected readonly ?array $list = null) {}

    /**
     * Reads the files, resolves the names and runs the reference checks; writes nothing but the raw copies.
     *
     * @param  string  $path  the catalogue directory (`--path`) the committed files are read from
     * @param  string  $runDir  where the raw copies go: <runs_path>/<Ymd-His>/<source>
     *
     * @throws RuntimeException when a file cannot be downloaded or read
     */
    abstract public function fetch(string $path, string $runDir): FetchResult;

    /**
     * @param  array{repo: string, path: string}  $file
     */
    protected function download(array $file, string $runDir): string
    {
        $text = $this->dataset->text($file['repo'], $file['path']);
        $target = $runDir.'/'.basename($file['repo']).'/'.$file['path'];
        File::ensureDirectoryExists(dirname($target));
        File::put($target, $text);

        return $text;
    }

    /**
     * The files of this fetch plus what the identity step adds: the resolved candidates in people.jsonl and
     * names.jsonl (only when there are new ones) and review.jsonl with this source's lines replaced.
     *
     * @param  array<string, list<array<string, mixed>>>  $own
     * @return array<string, list<array<string, mixed>>>
     */
    protected function assemble(array $own, CatalogueData $data, NameResolution $names, ReviewList $review): array
    {
        $new = $names->newPeople();
        if ($new['people'] !== []) {
            $own['people'] = [...$data->people, ...$new['people']];
            $own['names'] = [...$data->names, ...$new['names']];
        }
        $own['review'] = $review->merged($data->review);

        return $own;
    }

    /**
     * @return list<string>
     */
    protected function resolutionLines(NameResolution $names, ReviewList $review): array
    {
        $lines = ['Resolution:'];
        foreach ($names->counts() as $kind => $outcomes) {
            $tiers = [];
            $resolved = 0;
            foreach ($outcomes as $outcome => $count) {
                if (str_starts_with($outcome, 'tier')) {
                    $tiers[] = 'tier '.mb_substr($outcome, 4).': '.$count;
                    $resolved += $count;
                }
            }
            sort($tiers);
            $lines[] = sprintf('  %s: %d resolved (%s), %d ambiguous, %d unresolved', $kind, $resolved, $tiers === [] ? 'tier -' : implode(', ', $tiers), $outcomes['ambiguous'] ?? 0, $outcomes['unresolved'] ?? 0);
        }
        $reasons = [];
        foreach ($review->reasons() as $reason => $count) {
            $reasons[] = "{$reason} {$count}";
        }
        $lines[] = sprintf('  %d review lines written for %s%s', $review->count(), $review->source, $reasons === [] ? '' : ' ('.implode(', ', $reasons).')');

        return $lines;
    }

    /**
     * The "<repo>/<path>: N rows read, M skipped" line of one file.
     *
     * @param  array{repo: string, path: string}  $file
     */
    protected function fileLine(array $file, int $rows, int $skipped): string
    {
        return sprintf('  %s/%s: %d rows read, %d skipped', basename($file['repo']), $file['path'], $rows, $skipped);
    }
}
