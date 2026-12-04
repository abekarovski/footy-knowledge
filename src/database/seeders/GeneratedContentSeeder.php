<?php

namespace Database\Seeders;

use App\Content\ContentPack;
use App\Content\ContentSync;
use Illuminate\Database\Seeder;

/**
 * Syncs the generated files of the content pack (config content.path; ContentPack::GENERATED_FILES), the same sync
 * content:sync runs, by db:seed after CatalogueSeeder on every deploy: their items name entities the catalogue
 * stores. A pack without them is left alone. ContentPackSeeder, which runs first, has refused a pack with errors and
 * printed its warnings. The scopes are ScopeSeeder's.
 */
class GeneratedContentSeeder extends Seeder
{
    public function run(ContentSync $sync): void
    {
        $pack = ContentPack::load((string) config('content.path'));
        if (array_filter(array_keys(ContentPack::GENERATED_FILES), $pack->hasGenerated(...)) === []) {
            return;
        }

        foreach ($sync->runGenerated($pack)->lines() as $line) {
            $this->command?->line("  $line");
        }
    }
}
