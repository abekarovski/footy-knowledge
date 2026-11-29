<?php

namespace Database\Seeders;

use App\Catalogue\CatalogueSnapshot;
use App\Catalogue\CatalogueSync;
use Illuminate\Console\ManuallyFailedException;
use Illuminate\Database\Seeder;

/**
 * Syncs the Wikidata catalogue snapshot (config content.catalogue_path, database/catalogue) into the database: the
 * same idempotent sync as catalogue:sync, run by db:seed after ContentPackSeeder on every deploy. A snapshot with
 * errors (CatalogueSnapshot::checkDatabase included, which also refuses a content pack with errors) stops the seed
 * before anything is written: db:seed prints every error, without a stack trace, and exits non-zero.
 */
class CatalogueSeeder extends Seeder
{
    public function __construct(private readonly CatalogueSync $sync) {}

    public function run(): void
    {
        $path = (string) config('content.catalogue_path');
        $snapshot = CatalogueSnapshot::load($path);
        $snapshot->checkDatabase();
        if ($snapshot->errors() !== []) {
            // Command::run() prints a ManuallyFailedException's message and returns FAILURE.
            throw new ManuallyFailedException('The catalogue snapshot in '.$path.' has '.count($snapshot->errors())." error(s); nothing was written:\n".implode("\n", $snapshot->errors()));
        }

        foreach ($this->sync->run($snapshot)->lines() as $line) {
            $this->command?->line("  $line");
        }
    }
}
