<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // The content pack first: it owns the names and aliases of its entities, the catalogue fills in the rest.
        // The scopes last: their members and puzzles are derived from both.
        $this->call([ContentPackSeeder::class, CatalogueSeeder::class, ScopeSeeder::class]);
    }
}
