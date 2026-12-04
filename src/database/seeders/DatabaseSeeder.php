<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // The content pack first: it owns the names and aliases of its entities, the catalogue fills in the rest.
        // The entity words of Longest Word and the generated puzzles after both, because they come from entities of
        // either. The scopes last: their members and puzzles are derived from all of it.
        $this->call([
            ContentPackSeeder::class,
            CatalogueSeeder::class,
            LexiconSeeder::class,
            StepByStepGeneratedSeeder::class,
            ScopeSeeder::class,
        ]);
    }
}
