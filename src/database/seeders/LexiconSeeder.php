<?php

namespace Database\Seeders;

use App\Lexicon\EntityLexicon;
use Illuminate\Database\Seeder;

/**
 * Derives the Longest Word words of footballers, clubs and nations (App\Lexicon\EntityLexicon) from the catalogue
 * snapshot (config content.catalogue_path): the same idempotent derivation as lexicon:derive, run by db:seed after
 * CatalogueSeeder on every deploy, also when that one skipped the unchanged snapshot (the words follow the code and
 * the content pack too).
 */
class LexiconSeeder extends Seeder
{
    public function __construct(private readonly EntityLexicon $lexicon) {}

    public function run(): void
    {
        $report = $this->lexicon->derive((string) config('content.catalogue_path'));
        foreach ([...$report->lines(), ...$report->notes()] as $line) {
            $this->command?->line("  $line");
        }
    }
}
