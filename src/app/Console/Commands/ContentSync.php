<?php

namespace App\Console\Commands;

use App\Content\ContentPack;
use App\Content\ContentSync as Sync;
use App\Content\Wikidata\WikidataClient;
use App\Content\Wikidata\WikidataException;
use App\Lexicon\EntityLexicon;
use App\Scopes\ScopeResolver;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Validates the content pack (database/content, or --path), also against the database (ContentPack::checkDatabase),
 * and syncs it into the database: the hand-written files, then the generated ones the pack has (their entities are
 * the catalogue's, so an item the database lacks one of is skipped). A pack with errors is refused with every error
 * listed, on a dry run too; warnings are printed and the sync goes on. db:seed runs the same syncs (ContentPackSeeder,
 * GeneratedContentSeeder after the catalogue) on every deploy. The generated Step by Step puzzles (config
 * content.generated_path) are not synced here, only by db:seed (StepByStepGeneratedSeeder). A Wikidata failure of
 * --check-qids after the client's retries (a WikidataException) ends the command with one error line, before anything
 * is written; any other exception is a bug and propagates with its stack trace. After a sync that is not a dry run, it
 * resolves the scopes (App\Scopes\ScopeResolver) and derives the entity words of Longest Word
 * (App\Lexicon\EntityLexicon) from the catalogue snapshot (config content.catalogue_path), and prints their report
 * lines too.
 */
#[Signature('content:sync {--dry-run : Validate and report what would change, write nothing} {--path= : Pack directory instead of config content.path} {--check-qids : Also compare every entity with Wikidata (label and instance of); the User-Agent contact is CONTENT_CONTACT_EMAIL, else the repo URL}')]
#[Description('Validate the content pack and sync it into the database')]
class ContentSync extends Command
{
    public function handle(Sync $sync, ScopeResolver $resolver, EntityLexicon $lexicon): int
    {
        $path = $this->option('path');
        $path = is_string($path) && $path !== '' ? $path : (string) config('content.path');
        $pack = ContentPack::load($path);
        $pack->checkDatabase();
        if ($pack->errors() !== []) {
            $this->error('The content pack in '.$path.' has '.count($pack->errors()).' error(s); nothing was written:');
            foreach ($pack->errors() as $error) {
                $this->line("  $error");
            }

            return self::FAILURE;
        }

        if ($this->option('check-qids')) {
            try {
                $pack->checkQids(app(WikidataClient::class));
            } catch (WikidataException $e) {
                // squish: a RequestException message spans lines (status, then the body summary).
                $this->error('Wikidata check failed; nothing was written: '.Str::squish($e->getMessage()));

                return self::FAILURE;
            }
        }
        foreach ($pack->warnings() as $warning) {
            $this->warn("Warning: $warning");
        }

        $dryRun = (bool) $this->option('dry-run');
        $lines = $sync->run($pack, $dryRun)->lines();
        if ($pack->hasGenerated('associations-generated')) {
            $lines = [...$lines, ...$sync->runGenerated($pack, $dryRun)->lines()];
        }

        $this->info($dryRun ? 'Dry run: nothing was written. The sync would do:' : 'Content synced from '.$path.':');
        if (! $dryRun) {
            // Scope membership and the entity words are derived from the content and the catalogue; a dry run wrote
            // neither. A word that left the pack stays as an entity word when the catalogue derives it.
            $lines = [...$lines, ...$resolver->resolve()->lines(), ...$lexicon->derive((string) config('content.catalogue_path'))->lines()];
        }
        foreach ($lines as $line) {
            $this->line("  $line");
        }

        return self::SUCCESS;
    }
}
