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
use App\Models\FootballMatch;
use App\Models\Honour;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as Groups;
use Illuminate\Support\Facades\DB;

/**
 * The Step by Step candidates of the competitions that reach the popularity threshold, with every clue the synced
 * catalogue gives, hardest first (the ladder: type, rank, fact):
 *
 * 1. `entrant`: a team that played in an edition and neither won nor lost a final of the competition (`entrant:<team>`);
 * 2. `result`: the widest win of an edition (`match:<source ref>`);
 * 3. `runners_up`: a losing finalist (`runners_up:<edition>`);
 * 4. `type`: what kind of competition it is (`type`);
 * 5. `winners`: a winner, the two least known and the best known (`winner:<team>`).
 *
 * No clue comes from a conflicting row or from an edition that did not end before the as-of year. A builder offers
 * at most two of a type; the assembler keeps the least and the best known when it offers more.
 */
final class CompetitionClues
{
    private const int CHUNK = 100;

    /** The clues of each of the types entrant, result, runners_up and winners (winners: and the best known one). */
    private const int PER_TYPE = 2;

    public function __construct(private readonly StepSources $sources) {}

    /**
     * @param  array<string, int>  $minSitelinks  by kind; `competition` is read
     * @return list<StepCandidate> by QID number
     */
    public function candidates(array $minSitelinks, ?int $asOfYear): array
    {
        $candidates = [];

        Entity::query()
            ->where('kind', EntityKind::Competition)
            ->where('sitelinks', '>=', $minSitelinks['competition'])
            ->whereNotNull('wikidata_qid')
            ->with(['aliases', 'competition.nation.entity'])
            ->chunkById(self::CHUNK, function (Collection $entities) use (&$candidates, $asOfYear): void {
                $editions = Edition::query()->whereIn('competition_id', $entities->modelKeys())->with('entity')->get();
                $editionIds = $editions->map(fn (Edition $edition): int => $edition->entity_id)->all();
                $teams = ['nationalTeam.nation.entity', 'club.nation.entity'];
                $honours = Honour::query()->whereIn('edition_id', $editionIds)
                    ->with(array_map(fn (string $relation): string => "winner.$relation", $teams))->get()->groupBy('edition_id');
                $entries = EditionTeam::query()->whereIn('edition_id', $editionIds)
                    ->with(array_map(fn (string $relation): string => "team.$relation", $teams))->get()->groupBy('edition_id');
                $disputed = NationClues::disputedEditions($editionIds);
                $byCompetition = $editions->groupBy('competition_id');
                $seasons = $editions->reject(fn (Edition $edition): bool => isset($disputed[$edition->entity_id]))
                    ->sortBy(fn (Edition $edition): array => [$edition->first_year, $edition->last_year, $edition->season])
                    ->groupBy('competition_id');

                foreach ($entities as $entity) {
                    $competition = $entity->competition;

                    if ($competition !== null) {
                        $qid = (string) $entity->wikidata_qid;
                        $closed = $seasons->get($entity->id, new Collection)
                            ->filter(fn (Edition $edition): bool => NationClues::isClosed($edition, $asOfYear));
                        $resultOptions = $this->results($closed);
                        $results = NationClues::pick($resultOptions, self::PER_TYPE);
                        $entrants = NationClues::pick(
                            $this->entrants(
                                $closed, $entries, $this->decided($byCompetition->get($entity->id, new Collection), $honours, $entries),
                                $this->namedByResults($resultOptions, $results),
                            ),
                            self::PER_TYPE,
                        );
                        $runnersUp = NationClues::pick($this->runnersUp($closed, $honours, $entries), self::PER_TYPE);
                        $firstWins = $this->firstWins($closed, $honours);
                        $winners = $this->unique([...NationClues::pick($firstWins, self::PER_TYPE), ...NationClues::pick($firstWins, 1, most: true)]);
                        $type = $this->type($qid, $competition);

                        $candidates[] = new StepCandidate(
                            'competition', $qid, $entity->name, $entity->sitelinks, NationClues::aliases($entity), null, [],
                            [...$entrants, ...$results, ...$runnersUp, ...($type === null ? [] : [$type]), ...$winners],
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
                $editionQid = $edition->entity?->wikidata_qid;

                if ($editionQid !== null && $entry->stage === Stage::Final && ! $winners->contains('winner_id', $entry->team_id)) {
                    $options[] = $this->teamClue(
                        $entry->team, 'runners_up', 3, "runners_up:$editionQid", fn (string $team): string => "$team were runners-up in {$edition->season}",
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
                    $honour->winner, 'winners', 5, "winner:{$honour->winner->wikidata_qid}", fn (string $team): string => "Won by $team in {$edition->season}",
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
    private function teamClue(Entity $team, string $type, int $rank, string $fact, callable $text, array $sources, int $year): ?array
    {
        $named = $this->named($team);

        if ($named === null || $named->wikidata_qid === null || $team->wikidata_qid === null || $sources === []) {
            return null;
        }

        $tags = array_values(array_unique([$team->wikidata_qid, $named->wikidata_qid]));

        return [
            'clue' => new Clue($type, $rank, $text($named->name), $team->sitelinks ?? 0, $sources, $tags, $fact),
            'qid' => $team->wikidata_qid,
            'year' => $year,
        ];
    }

    /** The entity whose name a clue gives for a team: a club or nation itself, a national team's nation. Null for any other. */
    private function named(Entity $team): ?Entity
    {
        return match ($team->kind) {
            EntityKind::Club, EntityKind::Nation => $team,
            EntityKind::NationalTeam => $team->nationalTeam?->nation?->entity,
            default => null,
        };
    }

    /**
     * The teams that won or lost a final of the competition in any of its editions, a disputed or open one included.
     *
     * @param  Collection<int, Edition>  $editions  every edition of the competition
     * @param  Groups<int|string, Collection<int, Honour>>  $honours  by edition id
     * @param  Groups<int|string, Collection<int, EditionTeam>>  $entries  by edition id
     * @return array<int, true> by team id
     */
    private function decided(Collection $editions, Groups $honours, Groups $entries): array
    {
        $decided = [];

        foreach ($editions as $edition) {
            foreach ($honours->get($edition->entity_id, new Collection) as $honour) {
                $decided[$honour->winner_id] = true;
            }

            foreach ($entries->get($edition->entity_id, new Collection) as $entry) {
                if ($entry->stage === Stage::Final) {
                    $decided[$entry->team_id] = true;
                }
            }
        }

        return $decided;
    }

    /**
     * One clue per team that played in the competition and never won or lost a final of it: its first season that is
     * not conflicting and that no kept result clue names it in.
     *
     * @param  Groups<int, Edition>  $editions  oldest first
     * @param  Groups<int|string, Collection<int, EditionTeam>>  $entries  by edition id
     * @param  array<int, true>  $decided  the teams that won or lost a final, by team id
     * @param  array<string, true>  $named  "<edition id>:<team id>" of the teams a kept result clue names: a season that
     *                                      a result clue already implies is no entrant clue
     * @return list<array{clue: Clue, qid: string, year: int}>
     */
    private function entrants(Groups $editions, Groups $entries, array $decided, array $named): array
    {
        $options = [];

        foreach ($editions as $edition) {
            foreach ($entries->get($edition->entity_id, new Collection) as $entry) {
                if (isset($decided[$entry->team_id]) || isset($options[$entry->team_id]) || isset($named["{$edition->entity_id}:{$entry->team_id}"])
                    || $entry->confirmation === Confirmation::Conflicting) {
                    continue;
                }

                $option = $this->teamClue(
                    $entry->team, 'entrant', 1, "entrant:{$entry->team->wikidata_qid}", fn (string $team): string => "$team played in it in {$edition->season}",
                    NationClues::rowSources($entry, 'P1923', 'team'), $edition->first_year,
                );

                if ($option !== null) {
                    $options[$entry->team_id] = $option;
                }
            }
        }

        return array_values($options);
    }

    /**
     * The widest win of each edition: the largest goal margin, then the more goals, then the earlier day, then the
     * source reference; a draw and a conflicting match are none. The winner is named first. The clue's sitelinks are
     * the less known team's, so an edition is offered by its least known side.
     *
     * @param  Groups<int, Edition>  $editions
     * @return list<array{clue: Clue, qid: string, year: int, edition: int, teams: list<int>}>
     */
    private function results(Groups $editions): array
    {
        if ($editions->isEmpty()) {
            return [];
        }

        $ranked = FootballMatch::query()
            ->selectRaw('id, ROW_NUMBER() OVER (PARTITION BY edition_id ORDER BY ABS(CAST(home_score AS SIGNED) - CAST(away_score AS SIGNED)) DESC, home_score + away_score DESC, played_on, source_ref) AS widest')
            ->whereIn('edition_id', $editions->map(fn (Edition $edition): int => $edition->entity_id)->all())
            ->where('confirmation', '!=', Confirmation::Conflicting)
            ->whereColumn('home_score', '!=', 'away_score');
        $ids = DB::query()->fromSub($ranked, 'ranked')->where('widest', 1)->pluck('id')->all();
        $relations = ['homeTeam.nationalTeam.nation.entity', 'awayTeam.nationalTeam.nation.entity'];
        $editionOf = $editions->keyBy('entity_id');
        $options = [];

        foreach (FootballMatch::query()->whereIn('id', $ids)->with($relations)->get() as $match) {
            $homeWon = $match->home_score > $match->away_score;
            [$winner, $loser] = $homeWon ? [$match->homeTeam, $match->awayTeam] : [$match->awayTeam, $match->homeTeam];
            [$wins, $losses] = $homeWon ? [$match->home_score, $match->away_score] : [$match->away_score, $match->home_score];
            $edition = $editionOf->get($match->edition_id);
            $winnerNamed = $this->named($winner);
            $loserNamed = $this->named($loser);
            $sources = $this->matchSources($match);

            if ($edition === null || $winnerNamed === null || $loserNamed === null || $sources === []
                || $winner->wikidata_qid === null || $loser->wikidata_qid === null || $winnerNamed->wikidata_qid === null || $loserNamed->wikidata_qid === null) {
                continue;
            }

            $lesser = ($winner->sitelinks ?? 0) <= ($loser->sitelinks ?? 0) ? $winner : $loser;

            if (($winner->sitelinks ?? 0) === ($loser->sitelinks ?? 0)) {
                $lesser = NationClues::number($winner->wikidata_qid) <= NationClues::number($loser->wikidata_qid) ? $winner : $loser;
            }

            $options[] = [
                'clue' => new Clue(
                    'result', 2, "{$winnerNamed->name} beat {$loserNamed->name} $wins-$losses in it in {$edition->season}", $lesser->sitelinks ?? 0, $sources,
                    array_values(array_unique([$winner->wikidata_qid, $winnerNamed->wikidata_qid, $loser->wikidata_qid, $loserNamed->wikidata_qid])),
                    "match:{$match->source_ref}",
                ),
                'qid' => (string) $lesser->wikidata_qid,
                'year' => $edition->first_year,
                'edition' => $edition->entity_id,
                'teams' => [$winner->id, $loser->id],
            ];
        }

        return $options;
    }

    /**
     * The edition and team of every team a kept result clue names.
     *
     * @param  list<array{clue: Clue, qid: string, year: int, edition: int, teams: list<int>}>  $options  every result option
     * @param  list<Clue>  $kept  the clues picked from them
     * @return array<string, true> by "<edition id>:<team id>"
     */
    private function namedByResults(array $options, array $kept): array
    {
        $named = [];

        foreach ($options as $option) {
            if (in_array($option['clue'], $kept, true)) {
                foreach ($option['teams'] as $team) {
                    $named["{$option['edition']}:$team"] = true;
                }
            }
        }

        return $named;
    }

    /**
     * The sources of a match row: its own and, when set, the second one. Empty when no page can be built.
     *
     * @return list<array{url: string, note: string}>
     */
    private function matchSources(FootballMatch $match): array
    {
        $sources = [];

        foreach ([[$match->source, $match->source_ref, $match->retrieved_at], [$match->second_source, $match->second_source_ref, $match->second_retrieved_at]] as [$source, $ref, $retrievedAt]) {
            $built = $source === null ? null : StepSources::forRow($source, $ref, 'match', $retrievedAt);

            if ($built !== null) {
                $sources[] = $built;
            }
        }

        return $sources;
    }

    /**
     * The clues without a repeated text, the first of each kept.
     *
     * @param  list<Clue>  $clues
     * @return list<Clue>
     */
    private function unique(array $clues): array
    {
        $kept = [];

        foreach ($clues as $clue) {
            $kept[$clue->text] ??= $clue;
        }

        return array_values($kept);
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
            return new Clue('type', 4, $text, 0, [$this->sources->forColumn($qid, 'competition type')], [], 'type');
        }

        $nation = $competition->nation?->entity;

        if ($nation === null || $nation->wikidata_qid === null) {
            return null;
        }

        return new Clue(
            'type', 4, "$text {$nation->name}", $nation->sitelinks ?? 0,
            [$this->sources->forColumn($qid, 'competition type and nation')], [$nation->wikidata_qid], 'type',
        );
    }
}
