<?php

namespace App\Console\Commands;

use App\Scopes\ScopeResolver;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Derives scope_entities from every scope's rule and puzzle_scopes from puzzle_entities (App\Scopes\ScopeResolver),
 * writing only what differs. content:sync, catalogue:sync and db:seed (ScopeSeeder) run the same resolution after
 * a sync; this command is for manual runs.
 */
#[Signature('scopes:resolve')]
#[Description('Derive scope_entities and puzzle_scopes from the scopes and the catalogue')]
class ScopesResolve extends Command
{
    public function handle(ScopeResolver $resolver): int
    {
        $report = $resolver->resolve();

        $this->info('Scopes resolved:');
        foreach ($report->lines() as $line) {
            $this->line("  $line");
        }

        return self::SUCCESS;
    }
}
