<?php

namespace App\Console\Commands;

use App\Content\ContentPack;
use App\Content\ContentSync as Sync;
use App\Content\Wikidata\MissingContactException;
use App\Content\Wikidata\WikidataClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Validates the content pack (database/content, or --path), also against the database (ContentPack::checkDatabase),
 * and syncs it into the database. A pack with errors is refused with every error listed, on a dry run too; warnings
 * are printed and the sync goes on. db:seed runs the same sync (ContentPackSeeder) on every deploy.
 */
#[Signature('content:sync {--dry-run : Validate and report what would change, write nothing} {--path= : Pack directory instead of config content.path} {--check-qids : Also compare every entity with Wikidata (label and instance of); needs CONTENT_CONTACT_EMAIL}')]
#[Description('Validate the content pack and sync it into the database')]
class ContentSync extends Command
{
    public function handle(Sync $sync): int
    {
        $client = null;
        if ($this->option('check-qids')) {
            $client = app(WikidataClient::class);
            try {
                $client->assertContact();
            } catch (MissingContactException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }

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

        if ($client !== null) {
            try {
                $pack->checkQids($client);
            } catch (MissingContactException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }
        foreach ($pack->warnings() as $warning) {
            $this->warn("Warning: $warning");
        }

        $dryRun = (bool) $this->option('dry-run');
        $report = $sync->run($pack, $dryRun);

        $this->info($dryRun ? 'Dry run: nothing was written. The sync would do:' : 'Content synced from '.$path.':');
        foreach ($report->lines() as $line) {
            $this->line("  $line");
        }

        return self::SUCCESS;
    }
}
