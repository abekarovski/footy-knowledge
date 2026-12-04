<?php

namespace App\Console\Commands;

use App\Lexicon\EntityLexicon;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Derives the Longest Word words of footballers, clubs and nations from the catalogue snapshot (database/catalogue, or
 * --path) into lexicon_words (App\Lexicon\EntityLexicon), writing only what differs. catalogue:sync, content:sync and
 * db:seed (LexiconSeeder) run the same derivation; this command is for manual runs. It does not validate the snapshot
 * (catalogue:sync --dry-run does) and syncs nothing else: entity_id is empty for an entity the catalogue sync has not
 * stored.
 */
#[Signature('lexicon:derive {--dry-run : Report what would change, write nothing} {--path= : Snapshot directory instead of config content.catalogue_path}')]
#[Description('Derive the Longest Word words of footballers, clubs and nations from the catalogue snapshot')]
class LexiconDerive extends Command
{
    public function handle(EntityLexicon $lexicon): int
    {
        $path = $this->option('path');
        $path = is_string($path) && $path !== '' ? $path : (string) config('content.catalogue_path');
        $dryRun = (bool) $this->option('dry-run');

        try {
            $report = $lexicon->derive($path, $dryRun);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info($dryRun ? 'Dry run: nothing was written. The derivation would do:' : 'Entity words derived from '.$path.':');
        foreach ([...$report->lines(), ...$report->notes()] as $line) {
            $this->line("  $line");
        }

        return self::SUCCESS;
    }
}
