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
use App\Models\Goal;
use App\Models\Honour;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as Groups;
use Illuminate\Support\Facades\DB;

/**
 * The Step by Step candidates of the competitions that reach the popularity threshold, with every clue the synced
 * catalogue gives, hardest first (the ladder: type, rank, what it says):
 *
 * 1. `runners_up`: a losing finalist of an edition (`<team> were runners-up in <season>`);
 * 2. `final`: the score of an edition's final (`<winner> beat <loser> <a>-<b> in its <season> final`);
 * 3. `points`: a champion's points in a league season (`<team> won it with <n> points in <season>`);
 * 4. `host`: the host nation of an edition (`Hosted by <nation> in <season>`);
 * 5. `winners`: a winner, the least known (`Won by <team> in <season>`);
 * 6. `result`: the widest win of an edition (`<winner> beat <loser> <a>-<b> in it in <season>`);
 * 7. `top_scorer`: the person with the most goals in an edition (`<player> scored <n> goals in it in <season>`);
 * 8. `type`: what kind of competition it is;
 * 9. `top_winner`: a winner, the best known (`Won by <team> in <season>`).
 *
 * A builder offers at most one clue of a type. Each type in rank order takes its least known option (the best known
 * for `top_winner`) whose edition, teams and person no harder type of the candidate named, so one candidate never
 * names an edition or an entity twice. `runners_up`, `final`, `points`, `host`, `winners` and `type` carry the
 * predicate FirstClueCounter counts; `result`, `top_scorer` and `top_winner` carry none (a clue that names a person
 * never opens a puzzle). No clue comes from a conflicting row or from an edition that did not end before the as-of
 * year.
 */
final class CompetitionClues
{
    private const int CHUNK = 100;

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
                $editions = Edition::query()->whereIn('competition_id', $entities->modelKeys())->with(['entity', 'hostNation.entity'])->get();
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
                        $closed = $seasons->get($entity->id, new Collection)
                            ->filter(fn (Edition $edition): bool => NationClues::isClosed($edition, $asOfYear));
                        $wins = $this->wins($closed, $honours);
                        $used = [];

                        $clues = [
                            $this->take($this->runnersUp($closed, $honours, $entries), $used),
                            $this->take($this->finals($closed), $used),
                            $this->take($this->points($closed, $entries), $used),
                            $this->take($this->hosts($closed), $used),
                            $this->take($wins, $used),
                            $this->take($this->results($closed), $used),
                            $this->take($this->topScorers($closed), $used),
                            $this->type((string) $entity->wikidata_qid, $competition, $used),
                            $this->take($wins, $used, most: true, topWinner: true),
                        ];

                        $candidates[] = new StepCandidate(
                            'competition', (string) $entity->wikidata_qid, $entity->name, $entity->sitelinks, NationClues::aliases($entity), null, [],
                            array_values(array_filter($clues)),
                        );
                    }
                }
            });

        usort($candidates, fn (StepCandidate $a, StepCandidate $b): int => NationClues::number($a->qid) <=> NationClues::number($b->qid));

        return $candidates;
    }

    /**
     * The least known (or best known) option none of whose keys an earlier clue of the candidate has; its keys are
     * added to the used ones. Null when no option is left. With `$topWinner` the clue is a `top_winner` (rank 9, no
     * predicate) made from an option of `winners`.
     *
     * @param  list<array{clue: Clue, qid: string, year: int}>  $options
     * @param  list<string>  $used  the keys of the clues taken so far
     */
    private function take(array $options, array &$used, bool $most = false, bool $topWinner = false): ?Clue
    {
        $free = array_values(array_filter($options, fn (array $option): bool => array_intersect($option['clue']->keys, $used) === []));
        $clue = NationClues::pick($free, 1, $most)[0] ?? null;

        if ($clue === null) {
            return null;
        }

        if ($topWinner) {
            $clue = new Clue('top_winner', 9, $clue->text, $clue->sitelinks, $clue->sources, $clue->tags, $clue->fact, $clue->keys, null);
        }

        array_push($used, ...$clue->keys);

        return $clue;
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
            $editionQid = $edition->entity?->wikidata_qid;

            if ($editionQid === null || $winners->isEmpty() || $reached->contains(fn (EditionTeam $entry): bool => $entry->confirmation === Confirmation::Conflicting)) {
                continue;
            }

            foreach ($reached as $entry) {
                if ($entry->stage === Stage::Final && ! $winners->contains('winner_id', $entry->team_id)) {
                    $options[] = $this->teamClue(
                        $entry->team, 'runners_up', 1, "runners_up:$editionQid", $editionQid, fn (string $team): string => "$team were runners-up in {$edition->season}",
                        NationClues::rowSources($entry, 'P1923', 'team'), $edition->first_year,
                        fn (string $team): array => ['rule' => 'runner_up', 'season' => $edition->season, 'team' => $team],
                    );
                }
            }
        }

        return array_values(array_filter($options));
    }

    /**
     * The final of each edition that has exactly one, as a match that is not drawn and not conflicting.
     *
     * @param  Groups<int, Edition>  $editions
     * @return list<array{clue: Clue, qid: string, year: int}>
     */
    private function finals(Groups $editions): array
    {
        if ($editions->isEmpty()) {
            return [];
        }

        $matches = FootballMatch::query()
            ->whereIn('edition_id', $editions->map(fn (Edition $edition): int => $edition->entity_id)->all())
            ->where('round', 'Final')
            ->where('confirmation', '!=', Confirmation::Conflicting)
            ->with(['homeTeam.nationalTeam.nation.entity', 'awayTeam.nationalTeam.nation.entity'])
            ->get()
            ->groupBy('edition_id');
        $options = [];

        foreach ($editions as $edition) {
            $final = $matches->get($edition->entity_id, new Collection);

            if ($final->count() === 1) {
                $options[] = $this->matchClue($final->first(), $edition, 'final', 2);
            }
        }

        return array_values(array_filter($options));
    }

    /**
     * The points of the team in first place of a season: the only row with position 1, when it has points.
     *
     * @param  Groups<int, Edition>  $editions
     * @param  Groups<int|string, Collection<int, EditionTeam>>  $entries  by edition id
     * @return list<array{clue: Clue, qid: string, year: int}>
     */
    private function points(Groups $editions, Groups $entries): array
    {
        $options = [];

        foreach ($editions as $edition) {
            $first = $entries->get($edition->entity_id, new Collection)->filter(fn (EditionTeam $entry): bool => $entry->position === 1);
            $entry = $first->first();
            $editionQid = $edition->entity?->wikidata_qid;

            if ($first->count() !== 1 || $entry === null || $entry->points === null || $entry->confirmation === Confirmation::Conflicting || $editionQid === null) {
                continue;
            }

            $points = $entry->points;
            $options[] = $this->teamClue(
                $entry->team, 'points', 3, "points:$editionQid", $editionQid,
                fn (string $team): string => "$team won it with $points ".($points === 1 ? 'point' : 'points')." in {$edition->season}",
                NationClues::rowSources($entry, 'P1923', 'league table'), $edition->first_year,
                fn (string $team): array => ['rule' => 'points', 'season' => $edition->season, 'team' => $team, 'points' => $points],
            );
        }

        return array_values(array_filter($options));
    }

    /**
     * The host nation of each edition that has one, from the edition row.
     *
     * @param  Groups<int, Edition>  $editions
     * @return list<array{clue: Clue, qid: string, year: int}>
     */
    private function hosts(Groups $editions): array
    {
        $options = [];

        foreach ($editions as $edition) {
            $nation = $edition->hostNation?->entity;
            $editionQid = $edition->entity?->wikidata_qid;
            $sources = $this->editionSources($edition);

            if ($nation === null || $nation->wikidata_qid === null || $editionQid === null || $sources === [] || $edition->confirmation === Confirmation::Conflicting) {
                continue;
            }

            $options[] = [
                'clue' => new Clue(
                    'host', 4, "Hosted by {$nation->name} in {$edition->season}", $nation->sitelinks ?? 0, $sources, [$nation->wikidata_qid],
                    "host:$editionQid", ["edition:$editionQid", "entity:{$nation->wikidata_qid}"],
                    ['rule' => 'host', 'season' => $edition->season, 'nation' => $nation->wikidata_qid],
                ),
                'qid' => $nation->wikidata_qid,
                'year' => $edition->first_year,
            ];
        }

        return $options;
    }

    /**
     * Every win a clue can cite, one option per edition and winner: the options of `winners` (the least known team
     * first) and of `top_winner` (the best known).
     *
     * @param  Groups<int, Edition>  $editions  oldest first
     * @param  Groups<int|string, Collection<int, Honour>>  $honours  by edition id
     * @return list<array{clue: Clue, qid: string, year: int}>
     */
    private function wins(Groups $editions, Groups $honours): array
    {
        $options = [];

        foreach ($editions as $edition) {
            $editionQid = $edition->entity?->wikidata_qid;

            foreach ($honours->get($edition->entity_id, new Collection) as $honour) {
                if ($editionQid === null || $honour->winner->wikidata_qid === null) {
                    continue;
                }

                $options[] = $this->teamClue(
                    $honour->winner, 'winners', 5, "winner:{$honour->winner->wikidata_qid}", $editionQid, fn (string $team): string => "Won by $team in {$edition->season}",
                    NationClues::rowSources($honour, 'P1346', 'winner'), $edition->first_year,
                    fn (string $team): array => ['rule' => 'winner', 'season' => $edition->season, 'team' => $team],
                );
            }
        }

        return array_values(array_filter($options));
    }

    /**
     * A clue naming a team of an edition: a club or nation by its name, a national team by its nation's name. Null
     * for any other team, such as a person, and when nothing can be cited.
     *
     * @param  callable(string): string  $text
     * @param  list<array{url: string, note: string}>  $sources
     * @param  callable(string): array<string, int|string>  $match  the predicate, from the QID of the named entity
     * @return array{clue: Clue, qid: string, year: int}|null
     */
    private function teamClue(Entity $team, string $type, int $rank, string $fact, string $editionQid, callable $text, array $sources, int $year, callable $match): ?array
    {
        $named = $this->named($team);

        if ($named === null || $named->wikidata_qid === null || $team->wikidata_qid === null || $sources === []) {
            return null;
        }

        $tags = array_values(array_unique([$team->wikidata_qid, $named->wikidata_qid]));

        return [
            'clue' => new Clue(
                $type, $rank, $text($named->name), $team->sitelinks ?? 0, $sources, $tags, $fact,
                ["edition:$editionQid", "entity:{$named->wikidata_qid}"], $match($named->wikidata_qid),
            ),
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
     * The widest win of each edition: the largest goal margin, then the more goals, then the earlier day, then the
     * source reference; a draw and a conflicting match are none. The winner is named first. The clue's sitelinks are
     * the less known team's, so an edition is offered by its least known side.
     *
     * @param  Groups<int, Edition>  $editions
     * @return list<array{clue: Clue, qid: string, year: int}>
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
            $edition = $editionOf->get($match->edition_id);

            if ($edition !== null) {
                $options[] = $this->matchClue($match, $edition, 'result', 6);
            }
        }

        return array_values(array_filter($options));
    }

    /**
     * The clue of a match that has a winner: a `final` (with its predicate, fact `final:<edition>`) or a `result` (no
     * predicate, fact `match:<source ref>`). The winner is named first; the clue's sitelinks are the less known team's.
     * Null for a draw, a team no clue can name and a match without a source page.
     *
     * @return array{clue: Clue, qid: string, year: int}|null
     */
    private function matchClue(FootballMatch $match, Edition $edition, string $type, int $rank): ?array
    {
        if ($match->home_score === $match->away_score) {
            return null;
        }

        $homeWon = $match->home_score > $match->away_score;
        [$winner, $loser] = $homeWon ? [$match->homeTeam, $match->awayTeam] : [$match->awayTeam, $match->homeTeam];
        [$wins, $losses] = $homeWon ? [$match->home_score, $match->away_score] : [$match->away_score, $match->home_score];
        $winnerNamed = $this->named($winner);
        $loserNamed = $this->named($loser);
        $editionQid = $edition->entity?->wikidata_qid;
        $sources = $this->matchSources($match);

        if ($editionQid === null || $winnerNamed === null || $loserNamed === null || $sources === []
            || $winner->wikidata_qid === null || $loser->wikidata_qid === null || $winnerNamed->wikidata_qid === null || $loserNamed->wikidata_qid === null) {
            return null;
        }

        $lesser = ($winner->sitelinks ?? 0) <= ($loser->sitelinks ?? 0) ? $winner : $loser;

        if (($winner->sitelinks ?? 0) === ($loser->sitelinks ?? 0)) {
            $lesser = NationClues::number($winner->wikidata_qid) <= NationClues::number($loser->wikidata_qid) ? $winner : $loser;
        }

        $final = $type === 'final';

        return [
            'clue' => new Clue(
                $type, $rank,
                $final ? "{$winnerNamed->name} beat {$loserNamed->name} $wins-$losses in its {$edition->season} final"
                    : "{$winnerNamed->name} beat {$loserNamed->name} $wins-$losses in it in {$edition->season}",
                $lesser->sitelinks ?? 0, $sources,
                array_values(array_unique([$winner->wikidata_qid, $winnerNamed->wikidata_qid, $loser->wikidata_qid, $loserNamed->wikidata_qid])),
                $final ? "final:$editionQid" : "match:{$match->source_ref}",
                ["edition:$editionQid", "entity:{$winnerNamed->wikidata_qid}", "entity:{$loserNamed->wikidata_qid}"],
                $final ? [
                    'rule' => 'final', 'season' => $edition->season, 'winner' => $winnerNamed->wikidata_qid, 'loser' => $loserNamed->wikidata_qid,
                    'for' => $wins, 'against' => $losses,
                ] : null,
            ),
            'qid' => (string) $lesser->wikidata_qid,
            'year' => $edition->first_year,
        ];
    }

    /**
     * The person with the most goals of each edition: own goals do not count, a person with a conflicting goal or a
     * goal of a conflicting match in that edition is left out, and the lower QID number wins a tie.
     *
     * @param  Groups<int, Edition>  $editions
     * @return list<array{clue: Clue, qid: string, year: int}>
     */
    private function topScorers(Groups $editions): array
    {
        if ($editions->isEmpty()) {
            return [];
        }

        $conflicting = Confirmation::Conflicting->value;
        $counts = DB::table('goals')
            ->join('matches', 'matches.id', '=', 'goals.match_id')
            ->whereIn('matches.edition_id', $editions->map(fn (Edition $edition): int => $edition->entity_id)->all())
            ->whereNotNull('goals.person_id')
            ->groupBy('matches.edition_id', 'goals.person_id')
            ->selectRaw(
                'matches.edition_id AS edition_id, goals.person_id AS person_id, SUM(goals.own_goal = 0) AS goals, SUM(goals.confirmation = ? OR matches.confirmation = ?) AS disputed',
                [$conflicting, $conflicting],
            )
            ->get();
        $people = Entity::query()->whereIn('id', $counts->pluck('person_id')->unique()->all())->whereNotNull('wikidata_qid')->get()->keyBy('id');
        $top = [];

        foreach ($counts as $row) {
            $person = $people->get($row->person_id);
            $goals = (int) $row->goals;

            if ($person === null || (int) $row->disputed > 0 || $goals < 1) {
                continue;
            }

            $best = $top[$row->edition_id] ?? null;

            if ($best === null || $goals > $best['goals']
                || ($goals === $best['goals'] && NationClues::number((string) $person->wikidata_qid) < NationClues::number((string) $best['person']->wikidata_qid))) {
                $top[$row->edition_id] = ['person' => $person, 'goals' => $goals];
            }
        }

        $sources = $this->goalSources($top);
        $options = [];

        foreach ($editions as $edition) {
            $best = $top[$edition->entity_id] ?? null;
            $editionQid = $edition->entity?->wikidata_qid;
            $source = $best === null ? null : ($sources["{$edition->entity_id}:{$best['person']->id}"] ?? null);

            if ($best === null || $editionQid === null || $source === null) {
                continue;
            }

            $person = $best['person'];
            $options[] = [
                'clue' => new Clue(
                    'top_scorer', 7, "{$person->name} scored {$best['goals']} ".($best['goals'] === 1 ? 'goal' : 'goals')." in it in {$edition->season}",
                    $person->sitelinks ?? 0, [$source], [(string) $person->wikidata_qid], "top_scorer:$editionQid",
                    ["edition:$editionQid", "entity:{$person->wikidata_qid}"], null,
                ),
                'qid' => (string) $person->wikidata_qid,
                'year' => $edition->first_year,
            ];
        }

        return $options;
    }

    /**
     * The source of the first goal (by source reference) of each top scorer in the edition they top.
     *
     * @param  array<int|string, array{person: Entity, goals: int}>  $top  by edition id
     * @return array<string, array{url: string, note: string}> by "<edition id>:<person id>"
     */
    private function goalSources(array $top): array
    {
        if ($top === []) {
            return [];
        }

        $wanted = [];

        foreach ($top as $editionId => $best) {
            $wanted["$editionId:{$best['person']->id}"] = true;
        }

        $sources = [];
        $goals = Goal::query()
            ->whereIn('person_id', array_map(fn (array $best): int => $best['person']->id, array_values($top)))
            ->where('own_goal', false)
            ->whereHas('match', fn ($query) => $query->whereIn('edition_id', array_keys($top)))
            ->with('match')
            ->orderBy('source_ref')
            ->get();

        foreach ($goals as $goal) {
            $key = "{$goal->match->edition_id}:{$goal->person_id}";
            $built = isset($wanted[$key]) && ! isset($sources[$key]) ? StepSources::forRow($goal->source, $goal->source_ref, 'goal', $goal->retrieved_at) : null;

            if ($built !== null) {
                $sources[$key] = $built;
            }
        }

        return $sources;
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
     * The sources of an edition row: its own and, when set, the second one. Empty when no page can be built.
     *
     * @return list<array{url: string, note: string}>
     */
    private function editionSources(Edition $edition): array
    {
        $sources = [];

        foreach ([[$edition->source, $edition->source_ref, $edition->retrieved_at], [$edition->second_source, $edition->second_source_ref, $edition->second_retrieved_at]] as [$source, $ref, $retrievedAt]) {
            $built = $source === null ? null : StepSources::forRow($source, $ref, 'host nation', $retrievedAt);

            if ($built !== null) {
                $sources[] = $built;
            }
        }

        return $sources;
    }

    /**
     * What kind of competition it is. A league or cup is named with its nation, and gives no clue without one; an
     * award gives none. Type and nation are the ones the catalogue fixes for each competition. The nation joins the
     * used keys, for the clue after it.
     *
     * @param  list<string>  $used
     */
    private function type(string $qid, Competition $competition, array &$used): ?Clue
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
            return new Clue(
                'type', 8, $text, 0, [$this->sources->forColumn($qid, 'competition type')], [], 'type', [], ['rule' => 'type', 'type' => $competition->type->value],
            );
        }

        $nation = $competition->nation?->entity;

        if ($nation === null || $nation->wikidata_qid === null) {
            return null;
        }

        $used[] = "entity:{$nation->wikidata_qid}";

        return new Clue(
            'type', 8, "$text {$nation->name}", $nation->sitelinks ?? 0,
            [$this->sources->forColumn($qid, 'competition type and nation')], [$nation->wikidata_qid], 'type', ["entity:{$nation->wikidata_qid}"],
            ['rule' => 'type', 'type' => $competition->type->value, 'nation' => $nation->wikidata_qid],
        );
    }
}
