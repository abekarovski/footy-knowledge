<?php

namespace App\Console\Commands;

use App\Content\Drafting\DraftWriter;
use App\Content\Generation\QuickfireGenerator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Writes the generated Quickfire questions (App\Content\Generation\QuickfireGenerator) into the content pack,
 * quickfire-generated.json, on a developer machine only: the file is reviewed as a git diff and committed, and servers
 * sync it with content:sync. A rerun on the same snapshot and pack writes the same bytes. It reads the committed
 * snapshot and pack only: no network request, no database. A snapshot with errors writes nothing.
 */
#[Signature('content:generate-quickfire
    {--catalogue= : Snapshot directory instead of config content.catalogue_path}
    {--out= : File instead of <content.path>/quickfire-generated.json}')]
#[Description('Generate Quickfire questions from the confirmed facts of the catalogue snapshot; local only')]
class ContentGenerateQuickfire extends Command
{
    public function handle(QuickfireGenerator $generator): int
    {
        if (! app()->environment('local', 'testing')) {
            $this->error('content:generate-quickfire runs only locally (APP_ENV local); servers sync the committed pack with content:sync.');

            return self::FAILURE;
        }
        // The snapshot's people file is read as a stream, but the match facts of every year are kept: the same limit
        // as the fetch.
        ini_set('memory_limit', CatalogueFetch::MEMORY_LIMIT);

        $pack = mb_rtrim((string) config('content.path'), '/');
        $catalogue = (string) ($this->option('catalogue') ?: config('content.catalogue_path'));
        $out = (string) ($this->option('out') ?: "{$pack}/quickfire-generated.json");

        try {
            ['items' => $items, 'counts' => $counts] = $generator->generate($catalogue, $pack);
            File::ensureDirectoryExists(dirname($out));
            File::put($out, DraftWriter::encode($items));
        } catch (InvalidArgumentException|RuntimeException|JsonException $e) {
            $this->error('Nothing written: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line('Items per family:');
        foreach (QuickfireGenerator::FAMILIES as $family) {
            $this->line("  {$family}: {$counts["family:{$family}"]}");
        }
        $this->line('Items per level:');
        foreach ([1, 2, 3] as $level) {
            $this->line("  level {$level}: {$counts["level:{$level}"]}");
        }
        $this->line('Skipped:');
        foreach (QuickfireGenerator::SKIPS as $reason) {
            $this->line("  {$reason}: {$counts["skipped:{$reason}"]}");
        }
        $this->info("Wrote {$out} (".count($items).' items)');

        return self::SUCCESS;
    }
}
