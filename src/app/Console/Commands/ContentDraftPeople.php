<?php

namespace App\Console\Commands;

use App\Content\Drafting\DraftWriter;
use App\Content\Drafting\PeopleDrafter;
use App\Content\Wikidata\MissingContactException;
use App\Content\Wikidata\WikidataClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Drafts person entities from Wikidata into drafts/people-<date>.json. A person reviews each one, adds a tier 1 or 2
 * source and moves it into entities.json; content:sync never reads drafts/.
 */
#[Signature('content:draft-people {--min-sitelinks=40 : Only footballers with at least this many Wikidata sitelinks}')]
#[Description('Draft footballers from Wikidata into database/content/drafts/ (never the live pack)')]
class ContentDraftPeople extends Command
{
    public function handle(WikidataClient $wikidata, PeopleDrafter $drafter, DraftWriter $writer): int
    {
        $min = (string) $this->option('min-sitelinks');
        if (! ctype_digit($min) || (int) $min < 1) {
            $this->error("--min-sitelinks must be a positive whole number, \"{$min}\" given.");

            return self::FAILURE;
        }

        try {
            $wikidata->assertContact();
            $batch = $drafter->draft((int) $min);
        } catch (MissingContactException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($batch->skipped as $skipped) {
            $this->warn("Skipped {$skipped}");
        }
        $path = $writer->write('people-'.now()->toDateString().'.json', $batch->items);
        $this->info(count($batch->items)." drafted, written to {$path}");

        return self::SUCCESS;
    }
}
