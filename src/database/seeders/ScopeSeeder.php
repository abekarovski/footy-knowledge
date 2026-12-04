<?php

namespace Database\Seeders;

use App\Scopes\ScopeResolver;
use Illuminate\Database\Seeder;

/**
 * Derives scope_entities and puzzle_scopes (App\Scopes\ScopeResolver): the same idempotent resolution as
 * scopes:resolve, run by db:seed after ContentPackSeeder, CatalogueSeeder, GeneratedContentSeeder and
 * ConnectionsGeneratorSeeder on every deploy.
 */
class ScopeSeeder extends Seeder
{
    public function __construct(private readonly ScopeResolver $resolver) {}

    public function run(): void
    {
        foreach ($this->resolver->resolve()->lines() as $line) {
            $this->command?->line("  $line");
        }
    }
}
