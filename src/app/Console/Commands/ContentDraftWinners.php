<?php

namespace App\Console\Commands;

use App\Content\Drafting\DraftWriter;
use App\Content\Drafting\WinnersDrafter;
use App\Content\Wikidata\MissingContactException;
use App\Content\Wikidata\WikidataClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Drafts "Who won the <edition>?" Quickfire items for a competition into drafts/winners-<QID>.json, cross-checked
 * against the datasets. Disagreements are left out of the draft and listed in this command's output only.
 */
#[Signature('content:draft-winners {competition : The competition QID (supported: Q19317, the FIFA World Cup)}')]
#[Description('Draft competition winners from Wikidata, cross-checked against the datasets, into database/content/drafts/')]
class ContentDraftWinners extends Command
{
    public function handle(WikidataClient $wikidata, WinnersDrafter $drafter, DraftWriter $writer): int
    {
        $competition = (string) $this->argument('competition');
        if (preg_match('/^Q[1-9]\d*$/', $competition) !== 1) {
            $this->error("\"{$competition}\" is not a QID.");

            return self::FAILURE;
        }
        if (! array_key_exists($competition, WinnersDrafter::COMPETITIONS)) {
            $this->error("No dataset to cross-check {$competition} against. Supported: ".implode(', ', array_keys(WinnersDrafter::COMPETITIONS)));

            return self::FAILURE;
        }

        try {
            $wikidata->assertContact();
            $batch = $drafter->draft($competition);
        } catch (MissingContactException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($batch->skipped as $skipped) {
            $this->line("Skipped {$skipped}");
        }
        foreach ($batch->disagreements as $disagreement) {
            $this->warn("Disagreement: {$disagreement}");
        }
        $path = $writer->write("winners-{$competition}.json", $batch->items);
        $count = count($batch->disagreements);
        $this->info(count($batch->items).' drafted, '.$count.' '.Str::plural('disagreement', $count)." (left out), written to {$path}");

        return self::SUCCESS;
    }
}
