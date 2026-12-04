<?php

namespace App\Console\Commands;

use App\Content\Generation\ConnectionsGenerator;
use App\Enums\Game;
use App\Enums\PuzzleStatus;
use App\Models\Puzzle;
use App\Scopes\ScopeResolver;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Generates the Connections puzzles from the catalogue tables (App\Content\Generation\ConnectionsGenerator). db:seed
 * runs the same generation (ConnectionsGeneratorSeeder) on every deploy; this command is for manual runs. After a run
 * that is not a dry run, it resolves the scopes (App\Scopes\ScopeResolver) and prints their report lines too.
 */
#[Signature('content:generate-connections {--dry-run : Report what would change, write nothing}')]
#[Description('Generate the Connections puzzles from the catalogue tables')]
class ContentGenerateConnections extends Command
{
    public function handle(ConnectionsGenerator $generator, ScopeResolver $resolver): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $report = $generator->run($dryRun);

        $this->info($dryRun ? 'Dry run: nothing was written. The generator would do:' : 'Connections puzzles generated:');
        $lines = [...$report->lines(), ...$report->notes()];
        if (! $dryRun) {
            // Scope membership is derived from the puzzles' entity links; a dry run wrote none.
            $lines = [...$lines, ...$resolver->resolve()->lines()];
        }
        foreach ($lines as $line) {
            $this->line("  $line");
        }
        $this->line('Published Connections puzzles: '.Puzzle::query()->where('game', Game::Connections)->where('status', PuzzleStatus::Published)->count());

        return self::SUCCESS;
    }
}
