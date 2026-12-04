<?php

namespace App\Content\Generation;

use App\Content\ContentPack;
use App\Enums\EntityKind;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\Goal;
use App\Models\Honour;
use App\Models\Spell;
use App\Support\AnswerMatcher;
use Illuminate\Console\ManuallyFailedException;

/**
 * The items of the generated Step by Step file: the candidates of the five builders, read from the synced catalogue
 * tables and the sitelink counts of the catalogue snapshot (config content.catalogue_path), assembled by StepPuzzles
 * beside the hand-written puzzles of the content pack. It reads the database, those counts and the pack, writes nothing
 * and sends no request: the same database, counts and pack give the same items.
 *
 * No clue states a number of titles or a total over a competition's editions: the snapshot misses the 1999-2000
 * Champions League.
 */
final class StepByStepGenerator
{
    public function __construct(
        private readonly PersonClues $players,
        private readonly ClubClues $clubs,
        private readonly NationClues $nations,
        private readonly StadiumClues $stadiums,
        private readonly CompetitionClues $competitions,
        private readonly AnswerMatcher $matcher,
    ) {}

    /**
     * @return array{items: list<array<string, mixed>>, skipped: array<string, int>} as StepPuzzles::build() gives them
     *
     * @throws ManuallyFailedException when the content pack has errors
     */
    public function generate(): array
    {
        // The pack first: with errors in it there is nothing to read the catalogue for.
        $handWritten = $this->handWritten();
        $config = config('content.step_by_step');
        $asOfYear = $this->asOfYear();
        $sitelinks = Sitelinks::read((string) config('content.catalogue_path'));
        $candidates = [];

        // StepPuzzles takes the candidates by kind in this order, each builder's by QID number.
        foreach ([$this->players, $this->clubs, $this->nations, $this->stadiums, $this->competitions] as $builder) {
            array_push($candidates, ...$builder->candidates($config['min_sitelinks'], $asOfYear, $sitelinks));
        }

        return (new StepPuzzles($config, $this->matcher))->build($candidates, $handWritten, $this->nationNames());
    }

    /**
     * The answer and first step of every hand-written puzzle, from the pack as ContentPackSeeder loads it.
     *
     * @return list<array{answer: string, first: string}>
     */
    private function handWritten(): array
    {
        $path = (string) config('content.path');
        $pack = ContentPack::load($path);
        $pack->checkDatabase();
        if ($pack->errors() !== []) {
            throw new ManuallyFailedException('The content pack in '.$path.' has '.count($pack->errors())." error(s); nothing was written:\n".implode("\n", $pack->errors()));
        }

        return array_map(fn (array $puzzle): array => ['answer' => $puzzle['answer'], 'first' => $puzzle['steps'][0]['text']], $pack->stepByStep());
    }

    /**
     * The year of the newest retrieval date of the facts that name an edition or end in a year: an edition or spell
     * after it may not be over. Null without such a fact, and then no clue names an edition.
     */
    private function asOfYear(): ?int
    {
        $dates = array_filter([
            Spell::query()->max('retrieved_at'),
            Honour::query()->max('retrieved_at'),
            EditionTeam::query()->max('retrieved_at'),
            Goal::query()->max('retrieved_at'),
        ], is_string(...));

        // Y-m-d, so the newest date is the greatest text.
        return $dates === [] ? null : (int) mb_substr(max($dates), 0, 4);
    }

    /** @return list<string> the names no short form of a club or stadium may be */
    private function nationNames(): array
    {
        return array_values(Entity::query()->where('kind', EntityKind::Nation)->pluck('name')->all());
    }
}
