<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // The content pack first: it owns the names and aliases of its entities, the catalogue fills in the rest.
        // Then the Connections puzzles generated from those tables.
        // The scopes last: their members and puzzles are derived from all of it.
        $this->call([ContentPackSeeder::class, CatalogueSeeder::class, ConnectionsGeneratorSeeder::class, ScopeSeeder::class]);
    }
}
