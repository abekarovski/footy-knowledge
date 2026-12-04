<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // The content pack first: it owns the names and aliases of its entities, the catalogue fills in the rest.
        // The generated puzzles after the catalogue: they are built on its entities.
        // Then the entity words of Longest Word, derived from the catalogue snapshot and the pack's names; they and
        // the generated puzzles do not read each other.
        // The scopes last: their members and puzzles are derived from all of them.
        $this->call([ContentPackSeeder::class, CatalogueSeeder::class, GeneratedContentSeeder::class, LexiconSeeder::class, ScopeSeeder::class]);
    }
}
