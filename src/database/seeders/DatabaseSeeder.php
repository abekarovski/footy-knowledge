<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // The content pack first: it owns the names and aliases of its entities, the catalogue fills in the rest.
        // The generated Associations puzzles after the catalogue: they are built on its entities. Then what is derived
        // from the catalogue tables: the Connections puzzles generated from them and the entity words of Longest Word.
        // The generated Step by Step puzzles after both syncs, because their answers are entities of either. None of the
        // four reads another's rows. The scopes last: their members and puzzles are derived from all of it.
        $this->call([
            ContentPackSeeder::class,
            CatalogueSeeder::class,
            GeneratedContentSeeder::class,
            ConnectionsGeneratorSeeder::class,
            LexiconSeeder::class,
            StepByStepGeneratedSeeder::class,
            ScopeSeeder::class,
        ]);
    }
}
