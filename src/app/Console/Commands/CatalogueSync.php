<?php

namespace App\Console\Commands;

use App\Catalogue\CatalogueSnapshot;
use App\Catalogue\CatalogueSync as Sync;
use App\Scopes\ScopeResolver;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Validates the Wikidata catalogue snapshot (database/catalogue, or --path), also against the database and the
 * content pack (CatalogueSnapshot::checkDatabase), and syncs it into the database. A snapshot with errors is refused
 * with every error listed, on a dry run too. db:seed runs the same sync (CatalogueSeeder) on every deploy, after
 * the content pack. It never calls Wikidata: catalogue:fetch writes the snapshot locally. After a sync that is not a
 * dry run, it resolves the scopes (App\Scopes\ScopeResolver) and prints their report lines too.
 */
#[Signature('catalogue:sync {--dry-run : Validate and report what would change, write nothing} {--path= : Snapshot directory instead of config content.catalogue_path}')]
#[Description('Validate the Wikidata catalogue snapshot and sync it into the database')]
class CatalogueSync extends Command
{
    public function handle(Sync $sync, ScopeResolver $resolver): int
    {
        $path = $this->option('path');
        $path = is_string($path) && $path !== '' ? $path : (string) config('content.catalogue_path');
        $snapshot = CatalogueSnapshot::load($path);
        $snapshot->checkDatabase();
        if ($snapshot->errors() !== []) {
            $this->error('The catalogue snapshot in '.$path.' has '.count($snapshot->errors()).' error(s); nothing was written:');
            foreach ($snapshot->errors() as $error) {
                $this->line("  $error");
            }

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $report = $sync->run($snapshot, $dryRun);

        $this->info($dryRun ? 'Dry run: nothing was written. The sync would do:' : 'Catalogue synced from '.$path.':');
        $lines = $report->lines();
        if (! $dryRun) {
            // Scope membership is derived from the content and the catalogue; a dry run wrote neither.
            $lines = [...$lines, ...$resolver->resolve()->lines()];
        }
        foreach ($lines as $line) {
            $this->line("  $line");
        }

        return self::SUCCESS;
    }
}
