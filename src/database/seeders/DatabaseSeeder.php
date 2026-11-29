<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // The content pack first: it owns the names and aliases of its entities, the catalogue fills in the rest.
        $this->call([ContentPackSeeder::class, CatalogueSeeder::class]);
    }
}
