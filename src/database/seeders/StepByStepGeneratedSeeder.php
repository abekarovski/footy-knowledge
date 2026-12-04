<?php

namespace Database\Seeders;

use App\Content\Generation\StepByStepFile;
use App\Content\Generation\StepByStepSync;
use Illuminate\Console\ManuallyFailedException;
use Illuminate\Database\Seeder;

/**
 * Syncs the generated Step by Step puzzles (config content.generated_path, step-by-step-generated.json), run by db:seed
 * after ContentPackSeeder and CatalogueSeeder on every deploy, because its answers and tags are entities of both. A file
 * with errors (StepByStepFile::checkDatabase included) stops the seed before any of its puzzles is written: db:seed
 * prints every error, without a stack trace, and exits non-zero.
 */
class StepByStepGeneratedSeeder extends Seeder
{
    public function __construct(private readonly StepByStepSync $sync) {}

    public function run(): void
    {
        $path = (string) config('content.generated_path');
        $file = StepByStepFile::load($path);
        $errors = $file->errors() ?: $file->checkDatabase();
        if ($errors !== []) {
            // Command::run() prints a ManuallyFailedException's message and returns FAILURE.
            throw new ManuallyFailedException('The generated puzzles in '.$path.' have '.count($errors)." error(s); nothing was written:\n".implode("\n", $errors));
        }

        foreach ($this->sync->run($file)->lines() as $line) {
            $this->command?->line("  $line");
        }
    }
}
