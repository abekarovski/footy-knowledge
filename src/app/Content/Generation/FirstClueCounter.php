<?php

namespace App\Content\Generation;

use App\Enums\Confirmation;
use App\Enums\SpellRole;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * How many entities of a kind a first clue is true of, counted against the synced catalogue tables (the query
 * builder, never a model): the number of candidates a player has to choose from when the clue is all they get.
 *
 * `count($kind, $match)` takes the answer's kind (`player`, `club`, `nation`, `stadium`, `competition`) and the
 * `match` of a Clue: `['rule' => <a key of RULES>, ...params]`. Params are QIDs, ints and strings, never a database id.
 * It counts the distinct entities of that kind the predicate is true of, whatever their sitelinks. A row whose
 * `confirmation` is `conflicting` supports nothing and is left out. A team param is a club's or a national team's QID, or
 * a nation's (it stands for every national team of the nation; a nation answer counts through `national_teams.nation_id`).
 * A QID the catalogue lacks makes the rule true of nobody. The winner of a match is the side with more goals, then more
 * penalties, then the side of its `shootouts` row; a match with none of those has no winner.
 *
 * An unknown rule, or a rule of another kind, throws `InvalidArgumentException`. Results are kept per instance by kind
 * and match.
 */
final class FirstClueCounter
{
    /** @var array<string, list<string>> the kinds each rule counts */
    public const array RULES = [
        'shirt' => ['player'],
        'tournament_goals' => ['player'],
        'final_goal' => ['player'],
        'two_clubs' => ['player'],
        'club_spell' => ['player'],
        'club_goals' => ['player'],
        'title' => ['player'],
        'stage' => ['club', 'nation'],
        'honour' => ['club', 'nation'],
        'final' => ['club', 'nation', 'competition'],
        'result' => ['club', 'nation'],
        'runner_up' => ['club', 'competition'],
        'place' => ['club', 'stadium'],
        'founded' => ['club'],
        'stadium' => ['club'],
        'shootout' => ['nation'],
        'exit' => ['nation'],
        'host' => ['nation', 'competition'],
        'club_title' => ['stadium'],
        'club_stage' => ['stadium'],
        'club_founded' => ['stadium'],
        'opened' => ['stadium'],
        'in_use' => ['stadium'],
        'winner' => ['competition'],
        'points' => ['competition'],
        'type' => ['competition'],
    ];

    /** @var array<string, int> */
    private array $counts = [];

    /** @var array<string, ?array{id: int, kind: string}> */
    private array $entities = [];

    /** @var array<string, list<int>> */
    private array $teams = [];

    /**
     * @param  array<string, int|string>  $match
     *
     * @throws InvalidArgumentException on an unknown rule or a kind the rule does not count
     */
    public function count(string $kind, array $match): int
    {
        $key = $kind.'|'.json_encode($match, JSON_THROW_ON_ERROR);

        return $this->counts[$key] ??= $this->compute($kind, $match);
    }

    /** @param  array<string, int|string>  $match */
    private function compute(string $kind, array $match): int
    {
        $rule = $match['rule'] ?? null;
        if (! is_string($rule) || ! isset(self::RULES[$rule])) {
            throw new InvalidArgumentException('Unknown first clue rule "'.(is_string($rule) ? $rule : json_encode($rule)).'".');
        }
        if (! in_array($kind, self::RULES[$rule], true)) {
            throw new InvalidArgumentException("The first clue rule \"$rule\" does not count $kind.");
        }

        return match ($kind) {
            'player' => $this->players($rule, $match),
            'club', 'nation' => $this->teamKind($kind, $rule, $match),
            'stadium' => $this->stadiums($rule, $match),
            default => $this->competitions($rule, $match),
        };
    }

    // ---- players

    /** @param  array<string, int|string>  $m */
    private function players(string $rule, array $m): int
    {
        return match ($rule) {
            'shirt' => $this->squadPeople($m, (int) $m['number']),
            'title' => $this->squadPeople($m, isset($m['number']) ? (int) $m['number'] : null),
            'tournament_goals' => $this->tournamentGoals($m),
            'final_goal' => $this->finalGoal($m),
            'two_clubs' => $this->twoClubs($m),
            'club_spell' => $this->clubSpells($m, null),
            default => $this->clubSpells($m, (int) $m['goals']),
        };
    }

    /** @param  array<string, int|string>  $m */
    private function squadPeople(array $m, ?int $number): int
    {
        $query = DB::table('squads')->where('edition_id', $this->entityId((string) $m['edition']))
            ->whereIn('team_id', $this->teamIds((string) $m['team']));
        if ($number !== null) {
            $query->where('shirt_number', $number);
        }

        return $this->notConflicting($query)->distinct()->count('person_id');
    }

    /** @param  array<string, int|string>  $m */
    private function tournamentGoals(array $m): int
    {
        $query = DB::table('goals')->join('matches', 'matches.id', '=', 'goals.match_id')
            ->where('matches.edition_id', $this->entityId((string) $m['edition']))
            ->whereIn('goals.team_id', $this->teamIds((string) $m['team']))
            ->where('goals.own_goal', false)->whereNotNull('goals.person_id');
        $this->notConflicting($query, 'goals.confirmation');
        $this->notConflicting($query, 'matches.confirmation');

        $scorers = $query->groupBy('goals.person_id')->havingRaw('count(*) = ?', [(int) $m['goals']])->select('goals.person_id');

        return DB::query()->fromSub($scorers, 'scorers')->count();
    }

    /** @param  array<string, int|string>  $m */
    private function finalGoal(array $m): int
    {
        $query = DB::table('goals')->join('matches', 'matches.id', '=', 'goals.match_id')
            ->where('matches.edition_id', $this->entityId((string) $m['edition']))->where('matches.round', 'Final')
            ->where('goals.own_goal', false)->whereNotNull('goals.person_id');
        $this->notConflicting($query, 'goals.confirmation');
        $this->notConflicting($query, 'matches.confirmation');

        return $query->distinct()->count('goals.person_id');
    }

    /** @param  array<string, int|string>  $m */
    private function twoClubs(array $m): int
    {
        $ended = $this->spells((string) $m['first'])->where('ended_year', (int) $m['year'])->pluck('person_id')->all();
        $started = $this->spells((string) $m['second'])->where('started_year', (int) $m['year'])->pluck('person_id')->all();

        return count(array_intersect(array_unique($ended), array_unique($started)));
    }

    /** @param  array<string, int|string>  $m */
    private function clubSpells(array $m, ?int $goals): int
    {
        $query = $this->spells((string) $m['club'])->where('started_year', (int) $m['from'])->where('ended_year', (int) $m['to']);
        if ($goals !== null) {
            $query->where('league_goals', $goals);
        }

        return $query->distinct()->count('person_id');
    }

    private function spells(string $clubQid): Builder
    {
        return $this->notConflicting(DB::table('spells')->where('role', SpellRole::Player->value)
            ->where('team_kind', 'club')->where('team_id', $this->entityId($clubQid)));
    }

    // ---- clubs and nations

    /** @param  array<string, int|string>  $m */
    private function teamKind(string $kind, string $rule, array $m): int
    {
        if ($rule === 'host') {
            return DB::table('editions')->where('entity_id', $this->entityId((string) $m['edition']))->whereNotNull('host_nation_id')->count();
        }

        $ids = match ($rule) {
            'stage', 'exit' => $this->editionTeamIds($m, ['stage' => (string) $m['stage']]),
            'honour' => $this->winnerIds((string) $m['edition']),
            'runner_up' => $this->editionTeamIds($m, ['position' => 2]),
            'final' => $this->finalTeams($m),
            'result' => $this->resultTeams($m),
            'shootout' => $this->shootoutWinners($m),
            'place' => $this->clubIds(DB::table('clubs')->where('city', (string) $m['city']), $m),
            'founded' => DB::table('clubs')->where('founded_year', (int) $m['year'])->pluck('entity_id')->all(),
            default => $this->clubsAtStadium((string) $m['stadium']),
        };

        return $this->ofKind($kind, array_map('intval', $ids));
    }

    /**
     * @param  list<int|string>  $ids  team ids
     */
    private function ofKind(string $kind, array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        return $kind === 'club'
            ? DB::table('clubs')->whereIn('entity_id', $ids)->count()
            : DB::table('national_teams')->whereIn('entity_id', $ids)->whereNotNull('nation_id')->distinct()->count('nation_id');
    }

    /**
     * @param  array<string, int|string>  $m
     * @param  array<string, int|string>  $where
     * @return list<int|string>
     */
    private function editionTeamIds(array $m, array $where): array
    {
        $query = DB::table('edition_teams')->where('edition_id', $this->entityId((string) $m['edition']));
        foreach ($where as $column => $value) {
            $query->where($column, $value);
        }

        return $this->notConflicting($query)->pluck('team_id')->all();
    }

    /** @return list<int|string> */
    private function winnerIds(string $editionQid): array
    {
        return $this->notConflicting(DB::table('honours')->where('edition_id', $this->entityId($editionQid)))->pluck('winner_id')->all();
    }

    /**
     * @param  array<string, int|string>  $m
     * @return list<int>
     */
    private function finalTeams(array $m): array
    {
        $opponents = $this->teamIds((string) $m['opponent']);
        $teams = [];
        foreach ($this->matches($this->entityId((string) $m['edition']), 'Final') as $match) {
            foreach ([[$match->home_team_id, $match->away_team_id], [$match->away_team_id, $match->home_team_id]] as [$team, $other]) {
                if (in_array($other, $opponents, true) && ! in_array($team, $opponents, true)
                    && ($this->winner($match) === $team) === (bool) $m['won'] && $this->winner($match) !== null) {
                    $teams[] = $team;
                }
            }
        }

        return $teams;
    }

    /**
     * @param  array<string, int|string>  $m
     * @return list<int>
     */
    private function resultTeams(array $m): array
    {
        $opponents = $this->teamIds((string) $m['opponent']);
        $teams = [];
        foreach ($this->matches($this->entityId((string) $m['edition']), null) as $match) {
            foreach ([[$match->home_team_id, $match->away_team_id, $match->home_score, $match->away_score],
                [$match->away_team_id, $match->home_team_id, $match->away_score, $match->home_score]] as [$team, $other, $for, $against]) {
                if (in_array($other, $opponents, true) && ! in_array($team, $opponents, true)
                    && $for === (int) $m['for'] && $against === (int) $m['against']) {
                    $teams[] = $team;
                }
            }
        }

        return $teams;
    }

    /**
     * @param  array<string, int|string>  $m
     * @return list<int>
     */
    private function shootoutWinners(array $m): array
    {
        $opponents = $this->teamIds((string) $m['opponent']);
        $query = DB::table('shootouts')->join('matches', 'matches.id', '=', 'shootouts.match_id')
            ->where('matches.edition_id', $this->entityId((string) $m['edition']));
        $this->notConflicting($query, 'shootouts.confirmation');
        $this->notConflicting($query, 'matches.confirmation');
        $teams = [];
        foreach ($query->get(['shootouts.winner_team_id', 'matches.home_team_id', 'matches.away_team_id']) as $row) {
            $other = (int) $row->winner_team_id === (int) $row->home_team_id ? (int) $row->away_team_id : (int) $row->home_team_id;
            if (in_array($other, $opponents, true) && ! in_array((int) $row->winner_team_id, $opponents, true)) {
                $teams[] = (int) $row->winner_team_id;
            }
        }

        return $teams;
    }

    /**
     * @param  array<string, int|string>  $m
     * @return list<int|string>
     */
    private function clubIds(Builder $query, array $m): array
    {
        if (isset($m['nation'])) {
            $query->where('nation_id', $this->entityId((string) $m['nation']));
        }

        return $query->pluck('entity_id')->all();
    }

    /** @return list<int|string> */
    private function clubsAtStadium(string $stadiumQid): array
    {
        return $this->notConflicting(DB::table('club_stadiums')->where('stadium_id', $this->entityId($stadiumQid))->whereNull('to_year'))
            ->pluck('club_id')->all();
    }

    // ---- stadiums

    /** @param  array<string, int|string>  $m */
    private function stadiums(string $rule, array $m): int
    {
        $query = match ($rule) {
            'club_title' => $this->stadiumsOf($this->winnerIds((string) $m['edition'])),
            'club_stage' => $this->stadiumsOf($this->editionTeamIds($m, ['stage' => (string) $m['stage']])),
            'club_founded' => $this->stadiumsOf(DB::table('clubs')->where('founded_year', (int) $m['year'])->pluck('entity_id')->all()),
            'opened' => DB::table('stadiums')->where('opened_year', (int) $m['year']),
            'in_use' => $this->notConflicting(DB::table('club_stadiums')->where('from_year', (int) $m['year'])),
            default => DB::table('stadiums')->where('city', (string) $m['city']),
        };
        if ($rule === 'place' && isset($m['nation'])) {
            $query->where('nation_id', $this->entityId((string) $m['nation']));
        }

        return $query->distinct()->count($rule === 'opened' || $rule === 'place' ? 'entity_id' : 'stadium_id');
    }

    /** @param  list<int|string>  $clubIds */
    private function stadiumsOf(array $clubIds): Builder
    {
        return $this->notConflicting(DB::table('club_stadiums')->whereIn('club_id', $clubIds === [] ? [0] : $clubIds));
    }

    // ---- competitions

    /** @param  array<string, int|string>  $m */
    private function competitions(string $rule, array $m): int
    {
        if ($rule === 'type') {
            $query = DB::table('competitions')->where('type', (string) $m['type']);
            if (isset($m['nation'])) {
                $query->where('nation_id', $this->entityId((string) $m['nation']));
            }

            return $query->count();
        }

        $editions = DB::table('editions')->where('season', (string) $m['season'])->pluck('competition_id', 'entity_id')->all();
        if ($editions === []) {
            return 0;
        }
        $hits = [];
        foreach ($editions as $editionId => $competitionId) {
            if ($this->editionHolds($rule, (int) $editionId, $m)) {
                $hits[(int) $competitionId] = true;
            }
        }

        return count($hits);
    }

    /** @param  array<string, int|string>  $m */
    private function editionHolds(string $rule, int $editionId, array $m): bool
    {
        switch ($rule) {
            case 'host':
                return DB::table('editions')->where('entity_id', $editionId)
                    ->where('host_nation_id', $this->entityId((string) $m['nation']))->exists();
            case 'winner':
                return $this->notConflicting(DB::table('honours')->where('edition_id', $editionId)
                    ->whereIn('winner_id', $this->teamIds((string) $m['team'])))->exists();
            case 'runner_up':
                $teams = $this->teamIds((string) $m['team']);

                return $this->notConflicting(DB::table('edition_teams')->where('edition_id', $editionId)->whereIn('team_id', $teams)
                    ->where('stage', 'final'))->exists()
                    && ! $this->notConflicting(DB::table('honours')->where('edition_id', $editionId)->whereIn('winner_id', $teams))->exists();
            case 'points':
                return $this->notConflicting(DB::table('edition_teams')->where('edition_id', $editionId)
                    ->whereIn('team_id', $this->teamIds((string) $m['team']))->where('position', 1)->where('points', (int) $m['points']))->exists();
            default:
                $winners = $this->teamIds((string) $m['winner']);
                $losers = $this->teamIds((string) $m['loser']);
                foreach ($this->matches($editionId, 'Final') as $match) {
                    $home = in_array($match->home_team_id, $winners, true) && in_array($match->away_team_id, $losers, true);
                    $away = in_array($match->away_team_id, $winners, true) && in_array($match->home_team_id, $losers, true);
                    if (($home && $match->home_score === (int) $m['for'] && $match->away_score === (int) $m['against'])
                        || ($away && $match->away_score === (int) $m['for'] && $match->home_score === (int) $m['against'])) {
                        return true;
                    }
                }

                return false;
        }
    }

    // ---- shared

    /**
     * The matches of an edition, with the ids and scores as ints, not conflicting.
     *
     * @return list<object{id: int, home_team_id: int, away_team_id: int, home_score: int, away_score: int, home_pens: ?int, away_pens: ?int}>
     */
    private function matches(int $editionId, ?string $round): array
    {
        $query = DB::table('matches')->where('edition_id', $editionId);
        if ($round !== null) {
            $query->where('round', $round);
        }

        return array_map(fn (object $row): object => (object) [
            'id' => (int) $row->id, 'home_team_id' => (int) $row->home_team_id, 'away_team_id' => (int) $row->away_team_id,
            'home_score' => (int) $row->home_score, 'away_score' => (int) $row->away_score,
            'home_pens' => $row->home_pens === null ? null : (int) $row->home_pens,
            'away_pens' => $row->away_pens === null ? null : (int) $row->away_pens,
        ], $this->notConflicting($query)->get()->all());
    }

    /** The id of the team that won the match: more goals, else more penalties, else its shootouts row; null without one. */
    private function winner(object $match): ?int
    {
        if ($match->home_score !== $match->away_score) {
            return $match->home_score > $match->away_score ? $match->home_team_id : $match->away_team_id;
        }
        if ($match->home_pens !== null && $match->away_pens !== null && $match->home_pens !== $match->away_pens) {
            return $match->home_pens > $match->away_pens ? $match->home_team_id : $match->away_team_id;
        }
        $shootout = $this->notConflicting(DB::table('shootouts')->where('match_id', $match->id))->value('winner_team_id');

        return $shootout === null ? null : (int) $shootout;
    }

    /** @return int the id of the entity with that QID, 0 (no row has it) when the catalogue lacks it */
    private function entityId(string $qid): int
    {
        return $this->entity($qid)['id'] ?? 0;
    }

    /** @return list<int> the entity itself, or the national teams of a nation; none for an unknown QID */
    private function teamIds(string $qid): array
    {
        return $this->teams[$qid] ??= $this->resolveTeams($qid);
    }

    /** @return list<int> */
    private function resolveTeams(string $qid): array
    {
        $entity = $this->entity($qid);
        if ($entity === null) {
            return [];
        }

        return $entity['kind'] === 'nation'
            ? array_map('intval', DB::table('national_teams')->where('nation_id', $entity['id'])->pluck('entity_id')->all())
            : [$entity['id']];
    }

    /** @return ?array{id: int, kind: string} */
    private function entity(string $qid): ?array
    {
        if (! array_key_exists($qid, $this->entities)) {
            $row = DB::table('entities')->where('wikidata_qid', $qid)->first(['id', 'kind']);
            $this->entities[$qid] = $row === null ? null : ['id' => (int) $row->id, 'kind' => (string) $row->kind];
        }

        return $this->entities[$qid];
    }

    /** Leaves out the rows whose confirmation is conflicting (a row without one stays). */
    private function notConflicting(Builder $query, string $column = 'confirmation'): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull($column)->orWhere($column, '!=', Confirmation::Conflicting->value));
    }
}
