<?php

namespace App\Content\Generation;

use App\Enums\Confirmation;
use App\Enums\EntityKind;
use App\Enums\SpellRole;
use App\Enums\Stage;
use App\Models\ClubStadium;
use App\Models\Edition;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\FootballMatch;
use App\Models\Honour;
use App\Models\Shootout;
use App\Models\Spell;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

/**
 * The clues of the clubs: every club at or above the club threshold, read from the synced catalogue tables. The
 * ladder, hardest first (type, rank, fact, what the first clue counts, see `FirstClueCounter`):
 *
 * 1. `stage`: "Reached the final|semi-finals of the <edition>" (not won), `edition:<E>`.
 * 2. `result`: "Beat <opponent> <a>-<b> in the <edition>", the widest win, `edition:<E>`.
 * 3. `final`: "Beat <opponent> <a>-<b> in the final of the <edition>" ("on penalties" for a final decided by a shoot-out),
 *    "Lost the final of the <edition> to <opponent>", `edition:<E>`.
 * 4. `runner_up`: "Finished second in the <edition>", `edition:<E>`.
 * 5. `honour`: "Won the <edition>", `edition:<E>`.
 * 6. `founded`: "Founded in <year>".
 * 7. `top_scorer`: "<player> scored <n> league goals for them from <a> to <b>", `scorer:<person>`.
 * 8. `place`: "Based in <city>, <nation>" (else "A club from <nation>", else "Based in <city>"), `place`.
 * 9. `stadium`: "Plays its home games at <stadium>", `stadium:<stadium>`.
 * 10. `player`: "<player> played for them from <a> to <b>", the best known player but the top scorer, `player:<person>`.
 *
 * One clue of each type; the five edition types take different editions (each, in rank order, the least known usable
 * edition no harder type took; the result the widest win of one that is left), and an edition is never one the club
 * won for a stage, a runner-up or a lost final. Only types 1 to 6 and the city and stadium types carry a `match` (a
 * clue that names a person never opens a puzzle). Keys: `edition:<E>` for every edition, `entity:<QID>` for every
 * opponent, person, stadium and nation named, `place` for the location. An edition counts only when it ended before the
 * as-of year, is not disputed (a conflicting winner, a conflicting row of its teams) and every row has a citable source.
 * Only players at or above the player threshold are named.
 *
 * Sources and picks follow the rules PersonClues holds.
 */
final class ClubClues
{
    private const int CHUNK = 200;

    private const int WIN_CHUNK = 2000;

    public function __construct(private readonly StepSources $sources) {}

    /**
     * @param  array<string, int>  $minSitelinks  by kind
     * @param  int|null  $asOfYear  edition clues only for editions whose last year is before it; null: none
     * @return list<StepCandidate> by QID number
     */
    public function candidates(array $minSitelinks, ?int $asOfYear): array
    {
        $candidates = [];

        Entity::query()
            ->where('kind', EntityKind::Club)
            ->whereNotNull('wikidata_qid')
            ->where('sitelinks', '>=', $minSitelinks['club'])
            ->with(['club.nation.entity', 'aliases'])
            ->chunkById(self::CHUNK, function (Collection $clubs) use (&$candidates, $minSitelinks, $asOfYear): void {
                $ids = $clubs->modelKeys();
                $spells = Spell::query()->whereIn('team_id', $ids)->where('team_kind', EntityKind::Club)->where('role', SpellRole::Player)
                    ->whereIn('person_id', Entity::query()->select('id')->where('kind', EntityKind::Person)
                        ->whereNotNull('wikidata_qid')->where('sitelinks', '>=', $minSitelinks['player']))
                    ->with(['person.entity'])->get()->groupBy('team_id');
                $rows = EditionTeam::query()->whereIn('team_id', $ids)->where('team_kind', EntityKind::Club)
                    ->where(fn (Builder $query) => $query->whereIn('stage', [Stage::Final, Stage::SemiFinal])->orWhere('position', 2))
                    ->with(['edition.entity', 'edition.competition.entity'])->get();
                $honours = Honour::query()->whereIn('winner_id', $ids)->with(['edition.entity', 'edition.competition.entity'])->get();
                $homes = ClubStadium::query()->whereIn('club_id', $ids)->whereNull('to_year')->with(['stadium.entity'])->get()->groupBy('club_id');
                $matches = $asOfYear === null ? ['wins' => [], 'finals' => [], 'shootouts' => []] : $this->matches($ids, $asOfYear);
                $disputedTitles = Honour::query()
                    ->whereIn('edition_id', [...$honours->pluck('edition_id')->all(), ...$this->matchEditions($matches)])
                    ->where('confirmation', Confirmation::Conflicting)->pluck('edition_id')->all();
                $disputedStages = EditionTeam::query()->whereIn('edition_id', $rows->pluck('edition_id'))
                    ->where('confirmation', Confirmation::Conflicting)->pluck('edition_id')->all();
                $opponents = $this->opponents($matches);
                $editions = $this->editions($matches);
                $rows = $rows->groupBy('team_id');
                $honours = $honours->groupBy('winner_id');

                foreach ($clubs as $club) {
                    $candidates[] = $this->candidate($club, [
                        'spells' => array_values($spells->get($club->id)?->all() ?? []),
                        'rows' => array_values($rows->get($club->id)?->all() ?? []),
                        'honours' => array_values($honours->get($club->id)?->all() ?? []),
                        'homes' => array_values($homes->get($club->id)?->all() ?? []),
                        'wins' => $matches['wins'][$club->id] ?? [],
                        'finals' => $matches['finals'][$club->id] ?? [],
                        'shootouts' => $matches['shootouts'],
                        'disputedTitles' => $disputedTitles,
                        'disputedStages' => $disputedStages,
                        'opponents' => $opponents,
                        'editions' => $editions,
                    ], $asOfYear);
                }
            });

        return PersonClues::byQid($candidates);
    }

    /**
     * The order of the wins: the larger goal margin, then the more goals, then the earlier day, then the source reference.
     *
     * @return array{int, int, string, string}
     */
    private static function winKey(int $club, FootballMatch $match): array
    {
        [$for, $against] = $match->home_team_id === $club ? [$match->home_score, $match->away_score] : [$match->away_score, $match->home_score];

        return [-($for - $against), -($for + $against), $match->played_on->format('Y-m-d'), $match->source_ref];
    }

    /**
     * The clue of the least known edition among the options that no harder type took, which it then takes.
     *
     * @param  list<array{clue: Clue, edition: string, entity: Entity|null, year: int|null, tie: string}>  $options
     * @param  list<string>  $taken  edition QIDs
     */
    private static function leastKnown(array $options, array &$taken): ?Clue
    {
        $ordered = PersonClues::ordered($options, fn (array $option): array => [$option['entity'], $option['year'], $option['tie']]);

        foreach ($ordered as $option) {
            if (! in_array($option['edition'], $taken, true)) {
                $taken[] = $option['edition'];

                return $option['clue'];
            }
        }

        return null;
    }

    /**
     * The wins and the finals of the clubs in the editions that ended before the as-of year: per club the widest win
     * of each edition (a win of a match of an edition, between two clubs, not conflicting) and every final it played
     * with the winners of the shoot-outs.
     *
     * @param  list<int>  $ids  club entity ids
     * @return array{wins: array<int, array<int, FootballMatch>>, finals: array<int, list<FootballMatch>>, shootouts: array<int, int>}
     *                                                                                                                                 wins by club id and edition id; shootouts: winner team id by match id
     */
    private function matches(array $ids, int $asOfYear): array
    {
        $ended = Edition::query()->select('entity_id')->where('last_year', '<', $asOfYear);
        $clubs = fn (string $side, string $other): Closure => fn (Builder $query) => $query
            ->whereIn("{$side}_team_id", $ids)->where("{$side}_team_kind", EntityKind::Club)->where("{$other}_team_kind", EntityKind::Club);
        $played = fn (Builder $query): Builder => $query->where($clubs('home', 'away'))->orWhere($clubs('away', 'home'));

        $wins = [];
        FootballMatch::query()->whereIn('edition_id', $ended)->where('confirmation', '!=', Confirmation::Conflicting)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $home) => $home->where('home_score', '>', DB::raw('away_score'))->where($clubs('home', 'away')))
                ->orWhere(fn (Builder $away) => $away->where('away_score', '>', DB::raw('home_score'))->where($clubs('away', 'home'))))
            ->lazyById(self::WIN_CHUNK)
            ->each(function (FootballMatch $match) use (&$wins, $ids): void {
                $club = $match->home_score > $match->away_score ? $match->home_team_id : $match->away_team_id;

                if (! in_array($club, $ids, true)) {
                    return;
                }

                $held = $wins[$club][$match->edition_id] ?? null;

                if ($held === null || self::winKey($club, $match) < self::winKey($club, $held)) {
                    $wins[$club][$match->edition_id] = $match;
                }
            });

        $finals = [];
        $matches = FootballMatch::query()->whereIn('edition_id', $ended)->where('confirmation', '!=', Confirmation::Conflicting)
            ->where('round', 'Final')->where($played)->get();
        $shootouts = Shootout::query()->whereIn('match_id', $matches->modelKeys())->where('confirmation', '!=', Confirmation::Conflicting)
            ->pluck('winner_team_id', 'match_id')->map(fn (mixed $id): int => (int) $id)->all();

        foreach ($matches as $match) {
            foreach ([$match->home_team_id, $match->away_team_id] as $club) {
                if (in_array($club, $ids, true)) {
                    $finals[$club][] = $match;
                }
            }
        }

        return ['wins' => $wins, 'finals' => $finals, 'shootouts' => $shootouts];
    }

    /**
     * @param  array{wins: array<int, array<int, FootballMatch>>, finals: array<int, list<FootballMatch>>}  $matches
     * @return list<int>
     */
    private function matchEditions(array $matches): array
    {
        $editions = [];

        foreach ($matches['wins'] as $byEdition) {
            array_push($editions, ...array_keys($byEdition));
        }
        foreach ($matches['finals'] as $finals) {
            array_push($editions, ...array_map(fn (FootballMatch $match): ?int => $match->edition_id, $finals));
        }

        return array_values(array_unique(array_filter($editions)));
    }

    /**
     * The other side of every kept match.
     *
     * @param  array{wins: array<int, array<int, FootballMatch>>, finals: array<int, list<FootballMatch>>}  $matches
     * @return SupportCollection<int, Entity> by entity id
     */
    private function opponents(array $matches): SupportCollection
    {
        $ids = [];

        foreach ($matches['wins'] as $byEdition) {
            foreach ($byEdition as $match) {
                array_push($ids, $match->home_team_id, $match->away_team_id);
            }
        }
        foreach ($matches['finals'] as $finals) {
            foreach ($finals as $match) {
                array_push($ids, $match->home_team_id, $match->away_team_id);
            }
        }

        return Entity::query()->whereIn('id', array_unique($ids))->where('kind', EntityKind::Club)->get()->keyBy('id');
    }

    /**
     * @param  array{wins: array<int, array<int, FootballMatch>>, finals: array<int, list<FootballMatch>>}  $matches
     * @return SupportCollection<int, Edition> by edition id
     */
    private function editions(array $matches): SupportCollection
    {
        return Edition::query()->whereIn('entity_id', $this->matchEditions($matches))->with(['entity', 'competition.entity'])->get()->keyBy('entity_id');
    }

    /**
     * @param  array{
     *     spells: list<Spell>, rows: list<EditionTeam>, honours: list<Honour>, homes: list<ClubStadium>,
     *     wins: array<int, FootballMatch>, finals: list<FootballMatch>, shootouts: array<int, int>,
     *     disputedTitles: list<int>, disputedStages: list<int>,
     *     opponents: SupportCollection<int, Entity>, editions: SupportCollection<int, Edition>
     * }  $facts  spells: every player spell at the club of a person at or above the player threshold; rows: its finals,
     *            semi-finals and second places; honours: its titles; homes: its home stadiums without an end; wins:
     *            its widest win by edition id; finals: the finals it played; shootouts: the winner by match id;
     *            disputed*: the editions whose winner, or whose teams' rows, the sources disagree on
     */
    private function candidate(Entity $club, array $facts, ?int $asOfYear): StepCandidate
    {
        $qid = (string) $club->wikidata_qid;
        $won = array_map(fn (Honour $honour): int => $honour->edition_id, $facts['honours']);
        $taken = [];

        $founded = $club->club?->founded_year;

        // The founding year of a refounded club can be later than what the club did before: it is not given then.
        $before = [
            ...array_filter($facts['rows'], fn (EditionTeam $row): bool => ! in_array($row->edition_id, [...$won, ...$facts['disputedStages']], true)),
            ...array_filter($facts['honours'], fn (Honour $honour): bool => ! in_array($honour->edition_id, $facts['disputedTitles'], true)),
        ];

        if (array_any($before, fn (EditionTeam|Honour $row): bool => $row->edition !== null && $row->edition->last_year < $founded)) {
            $founded = null;
        }

        $scorers = $this->scorers($facts['spells']);
        $clues = [
            $this->stageClue($facts, $won, $asOfYear, $taken),
            $this->resultClue($facts, $club, $asOfYear, $taken),
            $this->finalClue($facts, $club, $won, $asOfYear, $taken),
            $this->runnerUpClue($facts, $won, $asOfYear, $taken),
            $this->honourClue($facts, $asOfYear, $taken),
            $founded === null ? null : new Clue(
                'founded', 6, "Founded in $founded", 0, [$this->sources::forColumn($qid, 'P571')], [], 'founded', [],
                ['rule' => 'founded', 'year' => $founded],
            ),
            $scorers['top_scorer'],
            $this->placeClue($club),
            $this->stadiumClue($qid, $facts['homes']),
            $scorers['top_player'],
        ];

        return new StepCandidate('club', $qid, $club->name, $club->sitelinks, PersonClues::aliases($club), null, [], array_values(array_filter($clues)));
    }

    /**
     * The player with the most league goals in one ended spell, and the most known other player.
     *
     * @param  list<Spell>  $spells  every player spell at the club of a person at or above the player threshold
     * @return array{top_scorer: Clue|null, top_player: Clue|null}
     */
    private function scorers(array $spells): array
    {
        $closed = array_values(array_filter(
            PersonClues::usableSpells($spells),
            fn (Spell $spell): bool => PersonClues::startsAfterBirth($spell, $spell->person?->born_year)
                && $spell->started_year !== null && $spell->ended_year !== null && $spell->person?->entity?->wikidata_qid !== null
                && PersonClues::rowSources($this->sources, $spell, 'P54', 'spell') !== [],
        ));
        $scoring = array_values(array_filter($closed, fn (Spell $spell): bool => (int) $spell->league_goals > 0
            && PersonClues::plausibleGoals((int) $spell->league_goals, $spell->league_apps, $spell->person?->position)));
        usort($scoring, fn (Spell $a, Spell $b): int => [-(int) $a->league_goals, NationClues::number((string) $a->person?->entity?->wikidata_qid), $a->started_year]
            <=> [-(int) $b->league_goals, NationClues::number((string) $b->person?->entity?->wikidata_qid), $b->started_year]);
        $scorer = $scoring[0] ?? null;

        $others = array_values(array_filter($closed, fn (Spell $spell): bool => $spell->person_id !== $scorer?->person_id));
        $top = PersonClues::ordered(
            $others,
            fn (Spell $spell): array => [$spell->person?->entity, $spell->started_year, $spell->source_ref],
            most: true,
        )[0] ?? null;

        return [
            'top_scorer' => $scorer === null ? null : $this->scorerClue($scorer),
            'top_player' => $top === null ? null : $this->playerClue($top),
        ];
    }

    private function scorerClue(Spell $spell): Clue
    {
        $goals = (int) $spell->league_goals;
        $person = $spell->person?->entity;

        return new Clue(
            'top_scorer',
            7,
            "{$person?->name} scored ".number_format($goals).($goals === 1 ? ' league goal' : ' league goals').' for them '.PersonClues::years($spell),
            $person->sitelinks ?? 0,
            PersonClues::rowSources($this->sources, $spell, 'P54', 'spell'),
            [],
            "scorer:{$person?->wikidata_qid}",
            ["entity:{$person?->wikidata_qid}"],
        );
    }

    private function playerClue(Spell $spell): Clue
    {
        $person = $spell->person?->entity;

        return new Clue(
            'player',
            10,
            "{$person?->name} played for them ".PersonClues::years($spell),
            $person->sitelinks ?? 0,
            PersonClues::rowSources($this->sources, $spell, 'P54', 'spell'),
            [],
            "player:{$person?->wikidata_qid}",
            ["entity:{$person?->wikidata_qid}"],
        );
    }

    /**
     * The edition of a row when a clue may name it: an entity and a competition with QIDs, and it ended.
     *
     * @return array{string, string}|null the edition's and its competition's QID
     */
    private function usable(?Edition $edition, ?int $asOfYear): ?array
    {
        $qid = $edition?->entity?->wikidata_qid;
        $competition = $edition?->competition?->entity?->wikidata_qid;

        return $edition === null || $qid === null || $competition === null || ! PersonClues::ended($edition, $asOfYear) ? null : [$qid, $competition];
    }

    /**
     * "Reached the final of the ...", "Reached the semi-finals of the ...": an edition the club did not win.
     *
     * @param  array<string, mixed>  $facts
     * @param  list<int>  $won  edition ids
     * @param  list<string>  $taken
     */
    private function stageClue(array $facts, array $won, ?int $asOfYear, array &$taken): ?Clue
    {
        $options = [];

        foreach ($facts['rows'] as $row) {
            $sources = PersonClues::rowSources($this->sources, $row, 'P1923', 'team');
            $usable = $this->usable($row->edition, $asOfYear);

            if (! in_array($row->stage, [Stage::Final, Stage::SemiFinal], true) || $row->position === 1 || $row->confirmation === Confirmation::Conflicting
                || $usable === null || $sources === [] || in_array($row->edition_id, [...$won, ...$facts['disputedStages']], true)) {
                continue;
            }

            $stage = $row->stage === Stage::Final ? 'final' : 'semi-finals';
            $options[] = [
                'clue' => new Clue(
                    'stage', 1, "Reached the $stage of the ".PersonClues::editionName($row->edition), $row->edition->entity->sitelinks ?? 0, $sources,
                    [$usable[1]], "edition:{$usable[0]}", ["edition:{$usable[0]}"],
                    ['rule' => 'stage', 'edition' => $usable[0], 'stage' => $row->stage->value],
                ),
                'edition' => $usable[0], 'entity' => $row->edition->entity, 'year' => $row->edition->first_year, 'tie' => (string) $row->source_ref,
            ];
        }

        return self::leastKnown($options, $taken);
    }

    /**
     * "Beat <opponent> <a>-<b> in the <edition>": the widest win of an edition no harder type took.
     *
     * @param  array<string, mixed>  $facts
     * @param  list<string>  $taken
     */
    private function resultClue(array $facts, Entity $club, ?int $asOfYear, array &$taken): ?Clue
    {
        $options = [];

        foreach ($facts['wins'] as $match) {
            $edition = $facts['editions']->get($match->edition_id);
            $usable = $this->usable($edition, $asOfYear);
            $home = $match->home_team_id === $club->id;
            $opponent = $facts['opponents']->get($home ? $match->away_team_id : $match->home_team_id);
            $sources = $this->matchSources($match);

            if ($usable === null || $opponent === null || $opponent->wikidata_qid === null || $sources === []
                || in_array($match->edition_id, $facts['disputedTitles'], true)) {
                continue;
            }

            [$for, $against] = $home ? [$match->home_score, $match->away_score] : [$match->away_score, $match->home_score];
            $options[] = [
                'key' => self::winKey($club->id, $match),
                'edition' => $usable[0],
                'clue' => new Clue(
                    'result', 2, "Beat {$opponent->name} $for-$against in the ".PersonClues::editionName($edition), $opponent->sitelinks ?? 0, $sources,
                    [$usable[1]], "edition:{$usable[0]}", ["edition:{$usable[0]}", "entity:{$opponent->wikidata_qid}"],
                    ['rule' => 'result', 'edition' => $usable[0], 'opponent' => $opponent->wikidata_qid, 'for' => $for, 'against' => $against],
                ),
            ];
        }

        usort($options, fn (array $a, array $b): int => $a['key'] <=> $b['key']);

        foreach ($options as $option) {
            if (! in_array($option['edition'], $taken, true)) {
                $taken[] = $option['edition'];

                return $option['clue'];
            }
        }

        return null;
    }

    /**
     * A final the club won ("Beat <opponent> <a>-<b> in the final of the ...", "... on penalties in the final ...") or
     * lost ("Lost the final of the ... to <opponent>"); a final without a winner and the final of an edition the club
     * won but lost here are none.
     *
     * @param  array<string, mixed>  $facts
     * @param  list<int>  $won  edition ids
     * @param  list<string>  $taken
     */
    private function finalClue(array $facts, Entity $club, array $won, ?int $asOfYear, array &$taken): ?Clue
    {
        $options = [];

        foreach ($facts['finals'] as $match) {
            $edition = $facts['editions']->get($match->edition_id);
            $usable = $this->usable($edition, $asOfYear);
            $home = $match->home_team_id === $club->id;
            $opponent = $facts['opponents']->get($home ? $match->away_team_id : $match->home_team_id);
            $winner = $this->winner($match, $facts['shootouts']);
            $sources = $this->matchSources($match);

            if ($usable === null || $opponent === null || $opponent->wikidata_qid === null || $winner === null || $sources === []
                || in_array($match->edition_id, $facts['disputedTitles'], true)
                || ($winner !== $club->id && in_array($match->edition_id, $won, true))) {
                continue;
            }

            $name = PersonClues::editionName($edition);
            $text = match (true) {
                $winner !== $club->id => "Lost the final of the $name to {$opponent->name}",
                $match->home_score === $match->away_score => "Beat {$opponent->name} on penalties in the final of the $name",
                default => "Beat {$opponent->name} ".($home ? "{$match->home_score}-{$match->away_score}" : "{$match->away_score}-{$match->home_score}")." in the final of the $name",
            };
            $options[] = [
                'clue' => new Clue(
                    'final', 3, $text, $opponent->sitelinks ?? 0, $sources, [$usable[1]], "edition:{$usable[0]}",
                    ["edition:{$usable[0]}", "entity:{$opponent->wikidata_qid}"],
                    ['rule' => 'final', 'edition' => $usable[0], 'opponent' => $opponent->wikidata_qid, 'won' => $winner === $club->id ? 1 : 0],
                ),
                'edition' => $usable[0], 'entity' => $edition->entity, 'year' => $edition->first_year, 'tie' => $match->source_ref,
            ];
        }

        return self::leastKnown($options, $taken);
    }

    /**
     * The team that won the match: the more goals, else the more penalties, else its shoot-out row; null without one.
     *
     * @param  array<int, int>  $shootouts  the winner by match id
     */
    private function winner(FootballMatch $match, array $shootouts): ?int
    {
        if ($match->home_score !== $match->away_score) {
            return $match->home_score > $match->away_score ? $match->home_team_id : $match->away_team_id;
        }
        if ($match->home_pens !== null && $match->away_pens !== null && $match->home_pens !== $match->away_pens) {
            return $match->home_pens > $match->away_pens ? $match->home_team_id : $match->away_team_id;
        }

        return $shootouts[$match->id] ?? null;
    }

    /**
     * "Finished second in the ...": a row with the position 2 of an edition the club did not win.
     *
     * @param  array<string, mixed>  $facts
     * @param  list<int>  $won  edition ids
     * @param  list<string>  $taken
     */
    private function runnerUpClue(array $facts, array $won, ?int $asOfYear, array &$taken): ?Clue
    {
        $options = [];

        foreach ($facts['rows'] as $row) {
            $sources = PersonClues::rowSources($this->sources, $row, 'P1923', 'team');
            $usable = $this->usable($row->edition, $asOfYear);

            if ($row->position !== 2 || $row->confirmation === Confirmation::Conflicting || $usable === null || $sources === []
                || in_array($row->edition_id, [...$won, ...$facts['disputedStages'], ...$facts['disputedTitles']], true)) {
                continue;
            }

            $options[] = [
                'clue' => new Clue(
                    'runner_up', 4, 'Finished second in the '.PersonClues::editionName($row->edition), $row->edition->entity->sitelinks ?? 0, $sources,
                    [$usable[1]], "edition:{$usable[0]}", ["edition:{$usable[0]}"], ['rule' => 'runner_up', 'edition' => $usable[0]],
                ),
                'edition' => $usable[0], 'entity' => $row->edition->entity, 'year' => $row->edition->first_year, 'tie' => (string) $row->source_ref,
            ];
        }

        return self::leastKnown($options, $taken);
    }

    /**
     * "Won the ...": a title whose winner is not disputed.
     *
     * @param  array<string, mixed>  $facts
     * @param  list<string>  $taken
     */
    private function honourClue(array $facts, ?int $asOfYear, array &$taken): ?Clue
    {
        $options = [];

        foreach ($facts['honours'] as $honour) {
            $sources = PersonClues::rowSources($this->sources, $honour, 'P1346', 'winner');
            $usable = $this->usable($honour->edition, $asOfYear);

            if ($usable === null || $sources === [] || $honour->confirmation === Confirmation::Conflicting
                || in_array($honour->edition_id, $facts['disputedTitles'], true)) {
                continue;
            }

            $options[] = [
                'clue' => new Clue(
                    'honour', 5, 'Won the '.PersonClues::editionName($honour->edition), $honour->edition->entity->sitelinks ?? 0, $sources,
                    [$usable[1]], "edition:{$usable[0]}", ["edition:{$usable[0]}"], ['rule' => 'honour', 'edition' => $usable[0]],
                ),
                'edition' => $usable[0], 'entity' => $honour->edition->entity, 'year' => $honour->edition->first_year, 'tie' => (string) $honour->source_ref,
            ];
        }

        return self::leastKnown($options, $taken);
    }

    /**
     * "Based in <city>, <nation>", else "A club from <nation>", else "Based in <city>". The fetch takes a club's nation
     * from its headquarters (P159) up the places they are located in (P131), else from its country (P17).
     */
    private function placeClue(Entity $club): ?Clue
    {
        $qid = (string) $club->wikidata_qid;
        $city = (string) $club->club?->city;
        $nation = $club->club?->nation?->entity;
        $nation = $nation?->wikidata_qid === null ? null : $nation;

        if ($city === '' && $nation === null) {
            return null;
        }

        $text = match (true) {
            $city !== '' && $nation !== null => "Based in $city, {$nation->name}",
            $nation !== null => "A club from {$nation->name}",
            default => "Based in $city",
        };
        $match = $city === '' ? null : ['rule' => 'place', 'city' => $city] + ($nation === null ? [] : ['nation' => (string) $nation->wikidata_qid]);

        return new Clue(
            'place', 8, $text, $nation === null ? 0 : $nation->sitelinks ?? 0,
            [$this->sources::forColumn($qid, $nation === null ? 'P159' : 'P159/P131/P17')],
            $nation === null ? [] : [(string) $nation->wikidata_qid], 'place', $nation === null ? ['place'] : ['place', "entity:{$nation->wikidata_qid}"], $match,
        );
    }

    /**
     * The best known current home stadium. The catalogue sync stores no reference with a club's stadiums: such a row
     * is cited with the club's page, whose home venues (P115) it comes from.
     *
     * @param  list<ClubStadium>  $homes  without an end
     */
    private function stadiumClue(string $club, array $homes): ?Clue
    {
        $disputed = array_map(
            fn (ClubStadium $home): int => $home->stadium_id,
            array_filter($homes, fn (ClubStadium $home): bool => $home->confirmation === Confirmation::Conflicting),
        );
        $sources = fn (ClubStadium $home): array => $home->source === null
            ? [$this->sources::forColumn($club, 'P115')]
            : PersonClues::rowSources($this->sources, $home, 'P115', 'stadium');
        $current = array_values(array_filter($homes, fn (ClubStadium $home): bool => ! in_array($home->stadium_id, $disputed, true)
            && $home->stadium?->entity?->wikidata_qid !== null
            && $sources($home) !== []));
        $home = PersonClues::ordered(
            $current,
            fn (ClubStadium $home): array => [$home->stadium?->entity, $home->from_year, $home->source_ref],
            most: true,
        )[0] ?? null;
        $stadium = $home?->stadium?->entity;

        if ($home === null || $stadium === null) {
            return null;
        }

        return new Clue(
            'stadium', 9, "Plays its home games at {$stadium->name}", $stadium->sitelinks ?? 0, $sources($home), [(string) $stadium->wikidata_qid],
            "stadium:{$stadium->wikidata_qid}", ["entity:{$stadium->wikidata_qid}"], ['rule' => 'stadium', 'stadium' => (string) $stadium->wikidata_qid],
        );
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
            $built = $source === null ? null : $this->sources::forRow($source, $ref, 'match', $retrievedAt);

            if ($built !== null) {
                $sources[] = $built;
            }
        }

        return $sources;
    }
}
