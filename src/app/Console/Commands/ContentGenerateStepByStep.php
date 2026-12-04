<?php

namespace App\Console\Commands;

use App\Catalogue\CatalogueSync;
use App\Content\Generation\StepByStepFile;
use App\Content\Generation\StepByStepGenerator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Writes the generated Step by Step puzzles (database/content/step-by-step-generated.json, or into --path) from the
 * synced catalogue, the snapshot's sitelink counts (sitelinks.jsonl) and the content pack. A developer runs it,
 * reviews the diff and commits the file; db:seed syncs it.
 * It refuses a database whose last catalogue sync was not of the committed snapshot (CatalogueSync::unchanged()),
 * since the file has to follow from what is committed, and a content pack with errors. It sends no request.
 */
#[Signature('content:generate-step-by-step {--path= : Directory to write the file into instead of config content.generated_path}')]
#[Description('Generate the Step by Step puzzles from the synced catalogue')]
class ContentGenerateStepByStep extends Command
{
    /** The kinds of answers, in the order the counts are printed. */
    private const array KINDS = ['player', 'club', 'nation', 'stadium', 'competition'];

    public function handle(StepByStepGenerator $generator): int
    {
        $catalogue = (string) config('content.catalogue_path');
        if (CatalogueSync::unchanged($catalogue) === null) {
            $this->error("The catalogue in $catalogue is not the one the database was last synced with: run content:sync and catalogue:sync first.");

            return self::FAILURE;
        }

        ['items' => $items, 'skipped' => $skipped] = $generator->generate();

        $path = $this->option('path');
        $path = is_string($path) && $path !== '' ? $path : (string) config('content.generated_path');
        File::ensureDirectoryExists($path);
        $file = mb_rtrim($path, '/').'/'.StepByStepFile::FILE;
        File::put($file, StepByStepFile::encode($items));

        $written = array_count_values(array_column($items, 'kind'));
        $kinds = array_map(fn (string $kind): string => "$kind ".($written[$kind] ?? 0), self::KINDS);
        $this->info('Wrote '.count($items)." puzzles to $file: ".implode(', ', $kinds).'.');

        ksort($skipped);
        $reasons = array_map(fn (string $reason, int $count): string => "$reason $count", array_keys($skipped), $skipped);
        $this->line('Skipped: '.implode(', ', $reasons));

        return self::SUCCESS;
    }
}
