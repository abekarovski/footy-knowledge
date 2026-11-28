<?php

namespace Database\Seeders;

use App\Content\ContentPack;
use App\Content\ContentSync;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Syncs the content pack (config content.path, database/content) into the database: the same idempotent sync
 * as content:sync, run by db:seed on every deploy. A pack with errors stops the seed with every error listed.
 */
class ContentPackSeeder extends Seeder
{
    public function __construct(private readonly ContentSync $sync) {}

    public function run(): void
    {
        $path = (string) config('content.path');
        $pack = ContentPack::load($path);
        if ($pack->errors() !== []) {
            throw new RuntimeException("The content pack in $path has errors:\n".implode("\n", $pack->errors()));
        }

        foreach ($pack->warnings() as $warning) {
            $this->command?->warn("Warning: $warning");
        }
        foreach ($this->sync->run($pack)->lines() as $line) {
            $this->command?->line("  $line");
        }
    }
}
