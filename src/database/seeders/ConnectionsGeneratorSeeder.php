<?php

namespace Database\Seeders;

use App\Content\Generation\ConnectionsGenerator;
use Illuminate\Database\Seeder;

/**
 * Generates the Connections puzzles from the catalogue tables (App\Content\Generation\ConnectionsGenerator): the same
 * idempotent generation as content:generate-connections, run by db:seed after CatalogueSeeder on every deploy. It
 * resolves no scopes: ScopeSeeder runs next.
 */
class ConnectionsGeneratorSeeder extends Seeder
{
    public function run(ConnectionsGenerator $generator): void
    {
        $report = $generator->run();
        foreach ([...$report->lines(), ...$report->notes()] as $line) {
            $this->command?->line("  $line");
        }
    }
}
