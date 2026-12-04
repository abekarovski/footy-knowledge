<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // The content pack first: it owns the names and aliases of its entities, the catalogue fills in the rest.
        // Then what is derived from both: the entity words of Longest Word, and the scopes' members and puzzles.
        $this->call([ContentPackSeeder::class, CatalogueSeeder::class, LexiconSeeder::class, ScopeSeeder::class]);
    }
}
