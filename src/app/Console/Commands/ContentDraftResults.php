<?php

namespace App\Console\Commands;

use App\Content\Drafting\DraftWriter;
use App\Content\Drafting\ResultsDrafter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Drafts World Cup match scores from one dataset into drafts/results-<source>-<season>.json, each cross-checked
 * against a second dataset (see ResultsDrafter). Disagreements are left out of the draft and listed in this
 * command's output only. Calls no Wikidata.
 */
#[Signature('content:draft-results {source : fjelstul (Fjelstul matches.csv) or worldcup (openfootball/worldcup.json)} {season : A men\'s World Cup year, 1930 to 2022}')]
#[Description('Draft World Cup results from a dataset, cross-checked against a second one, into database/content/drafts/')]
class ContentDraftResults extends Command
{
    public function handle(ResultsDrafter $drafter, DraftWriter $writer): int
    {
        $source = (string) $this->argument('source');
        $season = (string) $this->argument('season');
        if (($problem = ResultsDrafter::invalid($source, $season)) !== null) {
            $this->error($problem);

            return self::FAILURE;
        }

        $batch = $drafter->draft($source, $season);
        foreach ($batch->disagreements as $disagreement) {
            $this->warn("Disagreement: {$disagreement}");
        }
        $path = $writer->write("results-{$source}-{$season}.json", $batch->items);
        $count = count($batch->disagreements);
        $this->info(count($batch->items).' drafted, '.$count.' '.Str::plural('disagreement', $count)." (left out), written to {$path}");

        return self::SUCCESS;
    }
}
