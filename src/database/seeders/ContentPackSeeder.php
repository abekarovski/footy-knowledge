<?php

namespace Database\Seeders;

use App\Content\ContentPack;
use App\Content\ContentSync;
use Illuminate\Console\ManuallyFailedException;
use Illuminate\Database\Seeder;

/**
 * Syncs the content pack (config content.path, database/content) into the database: the same idempotent sync
 * as content:sync, run by db:seed on every deploy. A pack with errors (ContentPack::checkDatabase included) stops the
 * seed before anything is written: db:seed prints every error, without a stack trace, and exits non-zero.
 */
class ContentPackSeeder extends Seeder
{
    public function __construct(private readonly ContentSync $sync) {}

    public function run(): void
    {
        $path = (string) config('content.path');
        $pack = ContentPack::load($path);
        $pack->checkDatabase();
        if ($pack->errors() !== []) {
            // Command::run() prints a ManuallyFailedException's message and returns FAILURE.
            throw new ManuallyFailedException('The content pack in '.$path.' has '.count($pack->errors())." error(s); nothing was written:\n".implode("\n", $pack->errors()));
        }

        foreach ($pack->warnings() as $warning) {
            $this->command?->warn("Warning: $warning");
        }
        foreach ($this->sync->run($pack)->lines() as $line) {
            $this->command?->line("  $line");
        }
    }
}
