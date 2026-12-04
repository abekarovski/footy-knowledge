<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // The content pack first: it owns the names and aliases of its entities, the catalogue fills in the rest.
        // Then what is derived from the catalogue tables: the Connections puzzles generated from them and the entity
        // words of Longest Word. The scopes last: their members and puzzles are derived from all of it.
        $this->call([ContentPackSeeder::class, CatalogueSeeder::class, ConnectionsGeneratorSeeder::class, LexiconSeeder::class, ScopeSeeder::class]);
    }
}
