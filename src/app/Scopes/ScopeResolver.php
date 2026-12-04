<?php

namespace App\Scopes;

use App\Content\SyncReport;
use App\Enums\EntityKind;
use App\Enums\ScopeKind;
use App\Enums\TeamGender;
use App\Models\Puzzle;
use App\Puzzles\PuzzleTags;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of scope_entities and puzzle_scopes, both derived and never written by hand.
 *
 * scope_entities, per scope kind (X is the anchor):
 * - competition: X, its editions, their teams (edition_teams, clubs and national teams), the people in their squads,
 *   and the people with a spell at a club of an edition whose years overlap the edition's (a spell with no start
 *   year never overlaps, one with no end year is running). Spells at national teams never count here.
 * - era: the competition rule, limited to the editions whose first year is in from_year..to_year.
 * - nation: X, its men's national teams, the people with a spell at one of them (any role, any years), and the
 *   editions those teams played (edition_teams) with their competitions.
 * - club: X, the people with a spell at it (any role, any years), and the editions it played with their competitions.
 *
 * puzzle_scopes: a puzzle (of any status) belongs to a scope when it links at least one entity of a MEMBERSHIP_KINDS
 * kind (any role, context and tag included) and every such entity is in the scope's scope_entities. Nation and stadium
 * links never decide. resolve() first brings the tag links in line with puzzles.tags (App\Puzzles\PuzzleTags).
 */
class ScopeResolver
{
    /** The sections of resolve()'s report. */
    public const array SECTIONS = ['scope_entities', 'puzzle_scopes'];

    /**
     * The kinds whose puzzle links decide scope membership.
     *
     * @var list<EntityKind>
     */
    public const array MEMBERSHIP_KINDS = [
        EntityKind::Person, EntityKind::Club, EntityKind::NationalTeam, EntityKind::Competition, EntityKind::Edition,
    ];

    /** Rows per insert or delete statement. */
    private const int CHUNK = 1000;

    public function __construct(private readonly PuzzleTags $tags = new PuzzleTags) {}

    /**
     * Brings the tag links (not in the report), scope_entities and then puzzle_scopes in line with their sources, in
     * one transaction: inserts only the missing rows and deletes only the stale ones, so a second run writes nothing.
     */
    public function resolve(): SyncReport
    {
        return DB::transaction(function (): SyncReport {
            $this->tags->sync();
            $report = new SyncReport(self::SECTIONS);
            $this->apply('scope_entities', 'entity_id', $this->wantedScopeEntities(), $report);
            $this->apply('puzzle_scopes', 'puzzle_id', $this->wantedPuzzleScopes(), $report);

            return $report;
        });
    }

    /** Brings one puzzle's puzzle_scopes rows in line with its links and the stored scope_entities. */
    public function resolvePuzzle(Puzzle $puzzle): void
    {
        DB::transaction(function () use ($puzzle) {
            $this->apply('puzzle_scopes', 'puzzle_id', $this->wantedPuzzleScopes($puzzle->id), new SyncReport(self::SECTIONS), $puzzle->id);
        });
    }

    /**
     * Inserts the rows of $wanted that $table lacks and deletes the rows of $table that $wanted lacks; with
     * $puzzleId, only that puzzle's rows of $table are compared.
     *
     * @param  'scope_entities'|'puzzle_scopes'  $table
     * @param  'entity_id'|'puzzle_id'  $member  the column next to scope_id
     */
    private function apply(string $table, string $member, Builder $wanted, SyncReport $report, ?int $puzzleId = null): void
    {
        $same = fn (JoinClause $join) => $join->on('t.scope_id', '=', 'w.scope_id')->on("t.$member", '=', "w.$member");
        $stored = fn () => DB::table("$table as t")->when($puzzleId !== null, fn (Builder $q) => $q->where('t.puzzle_id', $puzzleId));

        $missing = DB::query()->fromSub($wanted, 'w')->leftJoin("$table as t", $same)->whereNull('t.scope_id')
            ->select('w.scope_id', "w.$member")->get();
        $stale = $stored()->leftJoinSub($wanted, 'w', $same)->whereNull('w.scope_id')
            ->select('t.scope_id', "t.$member")->get();
        $count = $stored()->count();

        foreach ($stale->groupBy('scope_id') as $scopeId => $rows) {
            foreach ($rows->pluck($member)->chunk(self::CHUNK) as $ids) {
                DB::table($table)->where('scope_id', $scopeId)->whereIn($member, $ids->all())->delete();
            }
        }
        foreach ($missing->chunk(self::CHUNK) as $rows) {
            DB::table($table)->insert($rows->map(fn (object $row) => [
                'scope_id' => (int) $row->scope_id, $member => (int) $row->{$member},
            ])->values()->all());
        }

        $report->add($table, SyncReport::CREATED, $missing->count());
        $report->add($table, SyncReport::DELETED, $stale->count());
        $report->add($table, SyncReport::UNCHANGED, $count - $stale->count());
    }

    /** Every (scope_id, entity_id) the scopes' rules give, without duplicates. */
    private function wantedScopeEntities(): Builder
    {
        $club = EntityKind::Club->value;
        $nationalTeam = EntityKind::NationalTeam->value;
        $scopes = fn (ScopeKind ...$kinds) => DB::table('scopes as s')
            ->whereIn('s.kind', array_map(fn (ScopeKind $kind) => $kind->value, $kinds));

        // competition and era: the scope's editions (an era only those whose first year is in its range).
        $editions = fn () => $scopes(ScopeKind::Competition, ScopeKind::Era)
            ->join('editions as e', 'e.competition_id', '=', 's.entity_id')
            ->where(fn (Builder $q) => $q->where('s.kind', ScopeKind::Competition->value)->orWhere(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->whereNull('s.from_year')->orWhereColumn('e.first_year', '>=', 's.from_year'))
                ->where(fn (Builder $q) => $q->whereNull('s.to_year')->orWhereColumn('e.first_year', '<=', 's.to_year'))));
        // nation: its men's national teams.
        $teams = fn () => $scopes(ScopeKind::Nation)
            ->join('national_teams as nt', 'nt.nation_id', '=', 's.entity_id')
            ->where('nt.gender', TeamGender::Men->value);

        $parts = [
            $scopes(...ScopeKind::cases())->select('s.id as scope_id', 's.entity_id as entity_id'),

            $editions()->select('s.id as scope_id', 'e.entity_id as entity_id'),
            $editions()->join('edition_teams as et', 'et.edition_id', '=', 'e.entity_id')
                ->select('s.id as scope_id', 'et.team_id as entity_id'),
            $editions()->join('squads as sq', 'sq.edition_id', '=', 'e.entity_id')
                ->select('s.id as scope_id', 'sq.person_id as entity_id'),
            $editions()->join('edition_teams as et', 'et.edition_id', '=', 'e.entity_id')
                ->join('spells as sp', fn (JoinClause $join) => $join->on('sp.team_id', '=', 'et.team_id')->on('sp.team_kind', '=', 'et.team_kind'))
                ->where('et.team_kind', $club)
                ->whereNotNull('sp.started_year')
                ->whereColumn('sp.started_year', '<=', 'e.last_year')
                ->where(fn (Builder $q) => $q->whereNull('sp.ended_year')->orWhereColumn('sp.ended_year', '>=', 'e.first_year'))
                ->select('s.id as scope_id', 'sp.person_id as entity_id'),

            $teams()->select('s.id as scope_id', 'nt.entity_id as entity_id'),
            $teams()->join('spells as sp', 'sp.team_id', '=', 'nt.entity_id')->where('sp.team_kind', $nationalTeam)
                ->select('s.id as scope_id', 'sp.person_id as entity_id'),
            $teams()->join('edition_teams as et', 'et.team_id', '=', 'nt.entity_id')->where('et.team_kind', $nationalTeam)
                ->select('s.id as scope_id', 'et.edition_id as entity_id'),
            $teams()->join('edition_teams as et', 'et.team_id', '=', 'nt.entity_id')->where('et.team_kind', $nationalTeam)
                ->join('editions as e', 'e.entity_id', '=', 'et.edition_id')
                ->select('s.id as scope_id', 'e.competition_id as entity_id'),

            $scopes(ScopeKind::Club)->join('spells as sp', 'sp.team_id', '=', 's.entity_id')->where('sp.team_kind', $club)
                ->select('s.id as scope_id', 'sp.person_id as entity_id'),
            $scopes(ScopeKind::Club)->join('edition_teams as et', 'et.team_id', '=', 's.entity_id')->where('et.team_kind', $club)
                ->select('s.id as scope_id', 'et.edition_id as entity_id'),
            $scopes(ScopeKind::Club)->join('edition_teams as et', 'et.team_id', '=', 's.entity_id')->where('et.team_kind', $club)
                ->join('editions as e', 'e.entity_id', '=', 'et.edition_id')
                ->select('s.id as scope_id', 'e.competition_id as entity_id'),
        ];

        $wanted = array_shift($parts);
        foreach ($parts as $part) {
            $wanted->union($part);
        }

        return $wanted;
    }

    /**
     * Every (scope_id, puzzle_id) where the puzzle links an entity of a MEMBERSHIP_KINDS kind in the scope and none
     * outside it; with $puzzleId, only that puzzle's.
     */
    private function wantedPuzzleScopes(?int $puzzleId = null): Builder
    {
        $kinds = array_map(fn (EntityKind $kind) => $kind->value, self::MEMBERSHIP_KINDS);

        return DB::table('scope_entities as se')
            ->join('puzzle_entities as pe', 'pe.entity_id', '=', 'se.entity_id')
            ->join('entities as en', 'en.id', '=', 'pe.entity_id')
            ->whereIn('en.kind', $kinds)
            ->when($puzzleId !== null, fn (Builder $q) => $q->where('pe.puzzle_id', $puzzleId))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('puzzle_entities as pe2')
                ->join('entities as en2', 'en2.id', '=', 'pe2.entity_id')
                ->whereColumn('pe2.puzzle_id', 'pe.puzzle_id')
                ->whereIn('en2.kind', $kinds)
                ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('scope_entities as se2')
                    ->whereColumn('se2.scope_id', 'se.scope_id')
                    ->whereColumn('se2.entity_id', 'pe2.entity_id')))
            ->distinct()
            ->select('se.scope_id', 'pe.puzzle_id');
    }
}
