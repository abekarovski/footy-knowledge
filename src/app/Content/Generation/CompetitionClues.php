<?php

namespace App\Content\Generation;

use App\Enums\CompetitionType;
use App\Enums\Confirmation;
use App\Enums\EntityKind;
use App\Enums\Stage;
use App\Models\Competition;
use App\Models\Edition;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\Honour;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as Groups;

/**
 * The Step by Step candidates of the competitions that reach the popularity threshold, with every clue the synced
 * catalogue gives: the losing finalists and the winners of its editions, and what kind of competition it is. No clue
 * comes from a conflicting row or from an edition that did not end before the as-of year.
 */
final class CompetitionClues
{
    private const int CHUNK = 100;

    private const int RUNNERS_UP = 2;

    /** Runner-up and winner clues together. */
    private const int TEAM_CLUES = 6;

    /** The counts candidates() was given. */
    private Sitelinks $sitelinks;

    public function __construct(private readonly StepSources $sources) {}

    /**
     * @param  array<string, int>  $minSitelinks  by kind; `competition` is read
     * @return list<StepCandidate> by QID number
     */
    public function candidates(array $minSitelinks, ?int $asOfYear, Sitelinks $sitelinks): array
    {
        $this->sitelinks = $sitelinks;
        $candidates = [];

        Entity::query()
            ->where('kind', EntityKind::Competition)
            ->whereIn('wikidata_qid', $sitelinks->atLeast($minSitelinks['competition']))
            ->with(['aliases', 'competition.nation.entity'])
            ->chunkById(self::CHUNK, function (Collection $entities) use (&$candidates, $asOfYear): void {
                $editions = Edition::query()->whereIn('competition_id', $entities->modelKeys())->get();
                $editionIds = $editions->map(fn (Edition $edition): int => $edition->entity_id)->all();
                $teams = ['nationalTeam.nation.entity', 'club.nation.entity'];
                $honours = Honour::query()->whereIn('edition_id', $editionIds)
                    ->with(array_map(fn (string $relation): string => "winner.$relation", $teams))->get()->groupBy('edition_id');
                $entries = EditionTeam::query()->whereIn('edition_id', $editionIds)
                    ->with(array_map(fn (string $relation): string => "team.$relation", $teams))->get()->groupBy('edition_id');
                $disputed = NationClues::disputedEditions($editionIds);
                $seasons = $editions->reject(fn (Edition $edition): bool => isset($disputed[$edition->entity_id]))
                    ->sortBy(fn (Edition $edition): array => [$edition->first_year, $edition->last_year, $edition->season])
                    ->groupBy('competition_id');

                foreach ($entities as $entity) {
                    $competition = $entity->competition;

                    if ($competition !== null) {
                        $qid = (string) $entity->wikidata_qid;
                        $closed = $seasons->get($entity->id, new Collection)
                            ->filter(fn (Edition $edition): bool => NationClues::isClosed($edition, $asOfYear));
                        $runnersUp = NationClues::pick($this->runnersUp($closed, $honours, $entries), self::RUNNERS_UP);
                        $winners = NationClues::pick($this->firstWins($closed, $honours), self::TEAM_CLUES - count($runnersUp));
                        $type = $this->type($qid, $competition);

                        $candidates[] = new StepCandidate(
                            'competition', $qid, $entity->name, $this->sitelinks->of($qid), NationClues::aliases($entity), null, [],
                            [...$runnersUp, ...$winners, ...($type === null ? [] : [$type])],
                        );
                    }
                }
            });

        usort($candidates, fn (StepCandidate $a, StepCandidate $b): int => NationClues::number($a->qid) <=> NationClues::number($b->qid));

        return $candidates;
    }

    /**
     * The teams that reached the final of an edition and did not win it. An edition without a known winner, or with a
     * conflicting finalist row, gives none.
     *
     * @param  Groups<int, Edition>  $editions
     * @param  Groups<int|string, Collection<int, Honour>>  $honours  by edition id
     * @param  Groups<int|string, Collection<int, EditionTeam>>  $entries  by edition id
     * @return list<array{clue: Clue, qid: string, year: int}>
     */
    private function runnersUp(Groups $editions, Groups $honours, Groups $entries): array
    {
        $options = [];

        foreach ($editions as $edition) {
            $winners = $honours->get($edition->entity_id, new Collection);
            $reached = $entries->get($edition->entity_id, new Collection)->filter(fn (EditionTeam $entry): bool => $entry->stage !== null);

            if ($winners->isEmpty() || $reached->contains(fn (EditionTeam $entry): bool => $entry->confirmation === Confirmation::Conflicting)) {
                continue;
            }

            foreach ($reached as $entry) {
                if ($entry->stage === Stage::Final && ! $winners->contains('winner_id', $entry->team_id)) {
                    $options[] = $this->teamClue(
                        $entry->team, 'runners_up', 1, fn (string $team): string => "$team were runners-up in {$edition->season}",
                        NationClues::rowSources($entry, 'P1923', 'team'), $edition->first_year,
                    );
                }
            }
        }

        return array_values(array_filter($options));
    }

    /**
     * One winner clue per team: its first win that can be cited.
     *
     * @param  Groups<int, Edition>  $editions  oldest first
     * @param  Groups<int|string, Collection<int, Honour>>  $honours  by edition id
     * @return list<array{clue: Clue, qid: string, year: int}>
     */
    private function firstWins(Groups $editions, Groups $honours): array
    {
        $options = [];

        foreach ($editions as $edition) {
            foreach ($honours->get($edition->entity_id, new Collection) as $honour) {
                if (isset($options[$honour->winner_id])) {
                    continue;
                }

                $option = $this->teamClue(
                    $honour->winner, 'winners', 2, fn (string $team): string => "Won by $team in {$edition->season}",
                    NationClues::rowSources($honour, 'P1346', 'winner'), $edition->first_year,
                );

                if ($option !== null) {
                    $options[$honour->winner_id] = $option;
                }
            }
        }

        return array_values($options);
    }

    /**
     * A clue naming a team of an edition: a club or nation by its name, a national team by its nation's name. Null
     * for any other winner, such as a person, and when nothing can be cited.
     *
     * @param  callable(string): string  $text
     * @param  list<array{url: string, note: string}>  $sources
     * @return array{clue: Clue, qid: string, year: int}|null
     */
    private function teamClue(Entity $team, string $type, int $rank, callable $text, array $sources, int $year): ?array
    {
        $named = match ($team->kind) {
            EntityKind::Club, EntityKind::Nation => $team,
            EntityKind::NationalTeam => $team->nationalTeam?->nation?->entity,
            default => null,
        };

        if ($named === null || $named->wikidata_qid === null || $team->wikidata_qid === null || $sources === []) {
            return null;
        }

        $tags = array_values(array_unique([$team->wikidata_qid, $named->wikidata_qid]));

        return [
            'clue' => new Clue($type, $rank, $text($named->name), $this->sitelinks->of($team->wikidata_qid), $sources, $tags),
            'qid' => $team->wikidata_qid,
            'year' => $year,
        ];
    }

    /**
     * What kind of competition it is. A league or cup is named with its nation, and gives no clue without one; an
     * award gives none. Type and nation are the ones the catalogue fixes for each competition.
     */
    private function type(string $qid, Competition $competition): ?Clue
    {
        $text = match ($competition->type) {
            CompetitionType::International => 'Contested by national teams',
            CompetitionType::Continental => 'Contested by clubs from across a continent',
            CompetitionType::League => 'Contested by clubs from',
            CompetitionType::Cup => 'A knockout competition for clubs from',
            CompetitionType::Award => null,
        };

        if ($text === null) {
            return null;
        }

        if (! in_array($competition->type, [CompetitionType::League, CompetitionType::Cup], true)) {
            return new Clue('type', 3, $text, 0, [$this->sources->forColumn($qid, 'competition type')], []);
        }

        $nation = $competition->nation?->entity;

        if ($nation === null || $nation->wikidata_qid === null) {
            return null;
        }

        return new Clue(
            'type', 3, "$text {$nation->name}", $this->sitelinks->of($nation->wikidata_qid),
            [$this->sources->forColumn($qid, 'competition type and nation')], [$nation->wikidata_qid],
        );
    }
}
