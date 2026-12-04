<?php

namespace App\Console\Commands;

use App\Catalogue\CatalogueSnapshot;
use App\Catalogue\CatalogueSync as Sync;
use App\Lexicon\EntityLexicon;
use App\Scopes\ScopeResolver;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Validates the catalogue snapshot (database/catalogue, or --path), also against the database and the
 * content pack (CatalogueSnapshot::checkDatabase), and syncs it into the database. A snapshot with errors is refused
 * with every error listed, on a dry run too. db:seed runs the same sync (CatalogueSeeder) on every deploy, after
 * the content pack. It never calls Wikidata: catalogue:fetch writes the snapshot locally. After a sync that is not a
 * dry run, it resolves the scopes (App\Scopes\ScopeResolver) and derives the entity words of Longest Word
 * (App\Lexicon\EntityLexicon) from the same snapshot, and prints their report lines too.
 *
 * A sync whose fingerprint (App\Catalogue\SyncFingerprint: the snapshot files, the content pack's entities.json and
 * the sync code: app/Catalogue recursively, config/catalogue.php, the models and enums it uses and the migrations) is the one the last real sync recorded is skipped with one line, before the snapshot is read, and
 * resolves no scopes and derives no words: both follow the content and the catalogue, and content:sync and db:seed
 * (ScopeSeeder, LexiconSeeder) redo them when the content changes. --force syncs regardless; --dry-run never skips and
 * never records.
 */
#[Signature('catalogue:sync {--dry-run : Validate and report what would change, write nothing} {--force : Sync although the snapshot is the one the last sync recorded} {--path= : Snapshot directory instead of config content.catalogue_path}')]
#[Description('Validate the catalogue snapshot (Wikidata, openfootball, martj42) and sync it into the database')]
class CatalogueSync extends Command
{
    public function handle(Sync $sync, ScopeResolver $resolver, EntityLexicon $lexicon): int
    {
        $path = $this->option('path');
        $path = is_string($path) && $path !== '' ? $path : (string) config('content.catalogue_path');
        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && ! $this->option('force') && ($fingerprint = Sync::unchanged($path)) !== null) {
            $this->info("Catalogue snapshot in $path unchanged since the last sync (fingerprint $fingerprint): skipped. --force syncs anyway.");

            return self::SUCCESS;
        }

        $snapshot = CatalogueSnapshot::load($path);
        $snapshot->checkDatabase();
        if ($snapshot->errors() !== []) {
            $this->error('The catalogue snapshot in '.$path.' has '.count($snapshot->errors()).' error(s); nothing was written:');
            foreach ($snapshot->errors() as $error) {
                $this->line("  $error");
            }

            return self::FAILURE;
        }

        $report = $sync->run($snapshot, $dryRun);

        $this->info($dryRun ? 'Dry run: nothing was written. The sync would do:' : 'Catalogue synced from '.$path.':');
        $lines = $report->lines();
        if (! $dryRun) {
            // Scope membership and the entity words are derived from the content and the catalogue; a dry run wrote
            // neither.
            $lines = [...$lines, ...$resolver->resolve()->lines(), ...$lexicon->derive($path)->lines()];
        }
        foreach ($lines as $line) {
            $this->line("  $line");
        }
        foreach ($report->notes() as $note) {
            $this->line("  $note");
        }

        // What the sources agree on, per kind of fact; and the reference check of a snapshot with the whole 2022 World Cup.
        if ($sync->confirmations() !== []) {
            $this->line('Confirmations:');
            foreach ($sync->confirmations() as $kind => $counts) {
                $this->line("  $kind: {$counts['confirmed']} confirmed, {$counts['single']} single, {$counts['conflicting']} conflicting");
            }
        }
        foreach ($sync->checkLines() as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }
}
