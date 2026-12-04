<?php

use App\Catalogue\EntityWriter;
use App\Content\SyncReport;
use App\Enums\CompetitionType;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\PuzzleSource;
use App\Enums\PuzzleStatus;
use App\Enums\ScopeKind;
use App\Enums\SpellRole;
use App\Enums\TeamGender;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\Puzzle;
use App\Models\Scope;
use App\Models\Spell;
use App\Models\Squad;
use App\Puzzles\ConnectionsSchema;
use App\Scopes\ScopeResolver;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

// ScopeResolver derives scope_entities from each scope's rule and puzzle_scopes from puzzle_entities. Every member
// list holds the scope's edition entities too, and a nation scope its men's national team (issue owner, #22).

function srCompetition(string $name, CompetitionType $type = CompetitionType::League): Entity
{
    return app(EntityWriter::class)->create(EntityKind::Competition, $name, ['type' => $type]);
}

function srEdition(Entity $competition, string $season): Entity
{
    return app(EntityWriter::class)->create(EntityKind::Edition, "$season {$competition->name}", [
        'competition_id' => $competition->id, 'season' => $season,
    ]);
}

function srEntity(EntityKind $kind, string $name): Entity
{
    return app(EntityWriter::class)->create($kind, $name);
}

function srPerson(string $name, ?Entity $nation = null): Entity
{
    return app(EntityWriter::class)->create(EntityKind::Person, $name, ['nation_id' => $nation?->id]);
}

function srNationalTeam(Entity $nation, TeamGender $gender = TeamGender::Men): Entity
{
    return app(EntityWriter::class)->create(EntityKind::NationalTeam, "{$nation->name} {$gender->value}", [
        'nation_id' => $nation->id, 'gender' => $gender,
    ]);
}

function srEditionTeam(Entity $edition, Entity $team): void
{
    EditionTeam::query()->create(['edition_id' => $edition->id, 'team_id' => $team->id, 'team_kind' => $team->kind]);
}

function srSquad(Entity $edition, Entity $team, Entity $person): void
{
    Squad::query()->create(['edition_id' => $edition->id, 'team_id' => $team->id, 'team_kind' => $team->kind, 'person_id' => $person->id]);
}

function srSpell(Entity $person, Entity $team, ?int $from, ?int $to): Spell
{
    return Spell::query()->create([
        'person_id' => $person->id, 'team_id' => $team->id, 'team_kind' => $team->kind, 'role' => SpellRole::Player,
        'started_year' => $from, 'ended_year' => $to,
    ]);
}

function srScope(ScopeKind $kind, Entity $anchor, ?int $from = null, ?int $to = null): Scope
{
    static $n = 0;
    $n++;

    return Scope::query()->create([
        'slug' => "scope-$n", 'name' => "Scope $n", 'kind' => $kind, 'entity_id' => $anchor->id, 'from_year' => $from, 'to_year' => $to,
    ]);
}

function srResolve(): SyncReport
{
    return app(ScopeResolver::class)->resolve();
}

/** @return list<int> */
function srMembers(Scope $scope): array
{
    return DB::table('scope_entities')->where('scope_id', $scope->id)->orderBy('entity_id')->pluck('entity_id')->all();
}

/** @return list<int> */
function srIds(Entity ...$entities): array
{
    $ids = array_map(fn (Entity $e) => $e->id, $entities);
    sort($ids);

    return $ids;
}

/**
 * A Connections puzzle whose left answers link $linked (in order; the other pairs link nothing).
 *
 * @param  list<Entity>  $linked
 */
function srPuzzle(array $linked, ?Entity $context = null, PuzzleStatus $status = PuzzleStatus::Draft): Puzzle
{
    $pairs = array_map(fn (int $i) => [
        'left' => ['text' => "Left $i", 'entity_id' => isset($linked[$i]) ? $linked[$i]->id : null],
        'right' => ['text' => "Right $i", 'entity_id' => null],
    ], range(0, ConnectionsSchema::PAIRS - 1));

    return Puzzle::query()->create([
        'game' => Game::Connections, 'source' => PuzzleSource::Authored, 'status' => $status,
        'content' => ['title' => 'Scope puzzle'], 'solution' => ['pairs' => $pairs], 'context_id' => $context?->id,
    ]);
}

/** A Quickfire puzzle: its context is its only link. */
function srQuickfire(?Entity $context): Puzzle
{
    return Puzzle::query()->create([
        'game' => Game::Quickfire, 'source' => PuzzleSource::Authored, 'context_id' => $context?->id,
        'content' => ['question' => 'Who won it?', 'options' => ['A', 'B', 'C', 'D']], 'solution' => ['answer_index' => 0],
    ]);
}

/**
 * The entities' Wikidata QIDs, as puzzles.tags holds them; an entity without one is given one.
 *
 * @return list<string>
 */
function srQids(Entity ...$entities): array
{
    return array_map(function (Entity $entity): string {
        if ($entity->wikidata_qid === null) {
            $entity->update(['wikidata_qid' => "Q98{$entity->id}"]);
        }

        return (string) $entity->wikidata_qid;
    }, array_values($entities));
}

/**
 * A Step by Step puzzle about $answer, tagged with exactly $tags.
 *
 * @param  list<Entity>  $tags
 */
function srSteps(Entity $answer, array $tags, ?Entity $context = null): Puzzle
{
    return Puzzle::query()->create([
        'game' => Game::StepByStep, 'source' => PuzzleSource::Authored, 'context_id' => $context?->id,
        'content' => ['steps' => array_map(fn (int $i) => "Step $i", range(1, 7))],
        'solution' => ['answer' => ['text' => $answer->name, 'entity_id' => $answer->id], 'extra_aliases' => []],
        'tags' => srQids(...$tags),
    ]);
}

/** @return list<int> */
function srScopesOf(Puzzle $puzzle): array
{
    return DB::table('puzzle_scopes')->where('puzzle_id', $puzzle->id)->orderBy('scope_id')->pluck('scope_id')->all();
}

/**
 * A Premier League scope: one edition 2022-23 with club A, a person at A 2021-2024 (in) and a person at another club
 * (out); also a nation and a stadium.
 *
 * @return array{scope: Scope, competition: Entity, edition: Entity, club: Entity, in: Entity, out: Entity, other: Entity, nation: Entity, stadium: Entity}
 */
function srLeague(): array
{
    $competition = srCompetition('Premier League');
    $edition = srEdition($competition, '2022-23');
    $club = srEntity(EntityKind::Club, 'Club A');
    $other = srEntity(EntityKind::Club, 'Club Elsewhere');
    srEditionTeam($edition, $club);
    $in = srPerson('Inside Player');
    $out = srPerson('Outside Player');
    srSpell($in, $club, 2021, 2024);
    srSpell($out, $other, 2021, 2024);

    return [
        'scope' => srScope(ScopeKind::Competition, $competition), 'competition' => $competition, 'edition' => $edition,
        'club' => $club, 'in' => $in, 'out' => $out, 'other' => $other,
        'nation' => srEntity(EntityKind::Nation, 'Some Nation'), 'stadium' => srEntity(EntityKind::Stadium, 'Some Stadium'),
    ];
}

describe('scope_entities', function () {
    it('holds a competition, its editions, their clubs and the people whose club spells overlap an edition', function () {
        $league = srCompetition('Premier League');
        $edition = srEdition($league, '2022-23');
        $a = srEntity(EntityKind::Club, 'Club A');
        $b = srEntity(EntityKind::Club, 'Club B');
        srEditionTeam($edition, $a);
        srEditionTeam($edition, $b);
        $during = srPerson('Spell 2021 to 2024');
        $ended = srPerson('Spell ended 2019');
        $started = srPerson('Spell started 2025');
        srSpell($during, $a, 2021, 2024);
        srSpell($ended, $b, 2015, 2019);
        srSpell($started, $a, 2025, null);
        $scope = srScope(ScopeKind::Competition, $league);

        $report = srResolve();

        expect(srMembers($scope))->toBe(srIds($league, $edition, $a, $b, $during))
            ->and($report->lines())->toBe(['scope_entities: 5 created', 'puzzle_scopes: nothing']);
    });

    it('never counts a spell with no start year', function () {
        $league = srCompetition('Premier League');
        $edition = srEdition($league, '2022-23');
        $club = srEntity(EntityKind::Club, 'Club A');
        srEditionTeam($edition, $club);
        srSpell(srPerson('No start'), $club, null, 2023);
        $scope = srScope(ScopeKind::Competition, $league);

        srResolve();

        expect(srMembers($scope))->toBe(srIds($league, $edition, $club));
    });

    it('counts a spell with no end year as running', function () {
        $league = srCompetition('Premier League');
        $edition = srEdition($league, '2022-23');
        $club = srEntity(EntityKind::Club, 'Club A');
        srEditionTeam($edition, $club);
        $running = srPerson('Running since 2020');
        srSpell($running, $club, 2020, null);
        $scope = srScope(ScopeKind::Competition, $league);

        srResolve();

        expect(srMembers($scope))->toBe(srIds($league, $edition, $club, $running));
    });

    it('counts a spell at year precision: one that ended in the edition\'s first year overlaps it', function () {
        $league = srCompetition('Premier League');
        $edition = srEdition($league, '2022-23');
        $club = srEntity(EntityKind::Club, 'Club A');
        srEditionTeam($edition, $club);
        $leftIn2022 = srPerson('Left in 2022');
        $joinedIn2023 = srPerson('Joined in 2023');
        srSpell($leftIn2022, $club, 2019, 2022);
        srSpell($joinedIn2023, $club, 2023, null);
        $scope = srScope(ScopeKind::Competition, $league);

        srResolve();

        expect(srMembers($scope))->toBe(srIds($league, $edition, $club, $leftIn2022, $joinedIn2023));
    });

    it('never counts a spell at a national team for the competition rule', function () {
        $cup = srCompetition('Mixed Cup', CompetitionType::Cup);
        $edition = srEdition($cup, '2022');
        $club = srEntity(EntityKind::Club, 'Club A');
        $team = srNationalTeam(srEntity(EntityKind::Nation, 'Testland'));
        srEditionTeam($edition, $club);
        srEditionTeam($edition, $team);
        $clubPlayer = srPerson('Club player');
        srSpell($clubPlayer, $club, 2020, 2024);
        srSpell(srPerson('International'), $team, 2020, null);
        $scope = srScope(ScopeKind::Competition, $cup);

        srResolve();

        expect(srMembers($scope))->toBe(srIds($cup, $edition, $club, $team, $clubPlayer));
    });

    it('holds a competition with national teams, its editions, their teams and the people in their squads only', function () {
        $worldCup = srCompetition('World Cup', CompetitionType::International);
        $edition = srEdition($worldCup, '2022');
        $france = srNationalTeam(srEntity(EntityKind::Nation, 'France'));
        $argentina = srNationalTeam(srEntity(EntityKind::Nation, 'Argentina'));
        srEditionTeam($edition, $france);
        srEditionTeam($edition, $argentina);
        $mbappe = srPerson('Kylian Mbappé');
        $messi = srPerson('Lionel Messi');
        srSquad($edition, $france, $mbappe);
        srSquad($edition, $argentina, $messi);
        srSpell($mbappe, $france, 2017, null);
        srSpell(srPerson('Capped but not in the squad'), $france, 2010, null);
        $scope = srScope(ScopeKind::Competition, $worldCup);

        srResolve();

        expect(srMembers($scope))->toBe(srIds($worldCup, $edition, $france, $argentina, $mbappe, $messi));
    });

    it('holds a nation, its men\'s national team, the people capped for it and the competitions and editions it played', function () {
        $spain = srEntity(EntityKind::Nation, 'Spain');
        $italy = srEntity(EntityKind::Nation, 'Italy');
        $spainMen = srNationalTeam($spain);
        $spainWomen = srNationalTeam($spain, TeamGender::Women);
        $italyMen = srNationalTeam($italy);
        $capped = srPerson('Capped for Spain');
        srSpell($capped, $spainMen, null, null);
        srPerson('Spanish but uncapped', $spain);
        srSpell(srPerson('Capped for Spain women'), $spainWomen, 2015, null);
        srSpell(srPerson('Capped for Italy', $spain), $italyMen, 2010, 2020);
        $worldCup = srCompetition('World Cup', CompetitionType::International);
        $played = srEdition($worldCup, '2010');
        srEditionTeam($played, $spainMen);
        srEditionTeam($played, $italyMen);
        $euro = srCompetition('Euro', CompetitionType::International);
        srEditionTeam(srEdition($euro, '2012'), $italyMen);
        srEditionTeam(srEdition(srCompetition('Women\'s World Cup', CompetitionType::International), '2023'), $spainWomen);
        $scope = srScope(ScopeKind::Nation, $spain);

        srResolve();

        expect(srMembers($scope))->toBe(srIds($spain, $spainMen, $capped, $worldCup, $played));
    });

    it('holds a club, the people with a spell at it and the competitions and editions it played', function () {
        $ajax = srEntity(EntityKind::Club, 'Ajax');
        $psv = srEntity(EntityKind::Club, 'PSV');
        $player = srPerson('Ajax player');
        $undated = srPerson('Ajax player, no years');
        srSpell($player, $ajax, 1990, 1995);
        srSpell($undated, $ajax, null, null);
        srSpell(srPerson('PSV player'), $psv, 1990, 1995);
        $eredivisie = srCompetition('Eredivisie');
        $season = srEdition($eredivisie, '2022-23');
        srEditionTeam($season, $ajax);
        srEditionTeam($season, $psv);
        srEditionTeam(srEdition(srCompetition('Other Cup', CompetitionType::Cup), '2022'), $psv);
        $scope = srScope(ScopeKind::Club, $ajax);

        srResolve();

        expect(srMembers($scope))->toBe(srIds($ajax, $player, $undated, $eredivisie, $season));
    });

    it('limits an era to the editions inside its season range', function () {
        $league = srCompetition('Premier League');
        $early = srEdition($league, '1990-91');
        $inside = srEdition($league, '1995-96');
        $late = srEdition($league, '2000-01');
        $oldClub = srEntity(EntityKind::Club, 'Old Club');
        $newClub = srEntity(EntityKind::Club, 'New Club');
        $laterClub = srEntity(EntityKind::Club, 'Later Club');
        srEditionTeam($early, $oldClub);
        srEditionTeam($inside, $newClub);
        srEditionTeam($late, $laterClub);
        srSpell(srPerson('Old player'), $oldClub, 1988, 1991);
        $newPlayer = srPerson('New player');
        srSpell($newPlayer, $newClub, 1994, 1997);
        $laterPlayer = srPerson('Later player');
        srSpell($laterPlayer, $laterClub, 1999, 2003);
        $since1992 = srScope(ScopeKind::Era, $league, 1992);
        $nineties = srScope(ScopeKind::Era, $league, 1992, 1999);

        srResolve();

        expect(srMembers($since1992))->toBe(srIds($league, $inside, $late, $newClub, $laterClub, $newPlayer, $laterPlayer))
            ->and(srMembers($nineties))->toBe(srIds($league, $inside, $newClub, $newPlayer));
    });

    it('resolves a competition with no editions to the competition only', function () {
        $league = srCompetition('Premier League');
        srEditionTeam(srEdition(srCompetition('Other League'), '2022-23'), srEntity(EntityKind::Club, 'Club A'));
        $scope = srScope(ScopeKind::Competition, $league);

        srResolve();

        expect(srMembers($scope))->toBe([$league->id]);
    });

    it('writes nothing on a second run', function () {
        $l = srLeague();
        srPuzzle([$l['in'], $l['club']]);
        srResolve();
        $rows = fn () => [
            DB::table('scope_entities')->orderBy('scope_id')->orderBy('entity_id')->get()->all(),
            DB::table('puzzle_scopes')->orderBy('puzzle_id')->orderBy('scope_id')->get()->all(),
        ];
        $before = $rows();

        $writes = 0;
        DB::listen(function (QueryExecuted $query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $writes += 1;
            }
        });
        $report = srResolve();

        expect($report->changed())->toBeFalse()
            ->and($report->lines())->toBe(['scope_entities: 4 unchanged', 'puzzle_scopes: 1 unchanged'])
            ->and($writes)->toBe(0)
            ->and($rows())->toEqual($before);
    });

    it('removes a person whose spell was deleted on the next run', function () {
        $l = srLeague();
        $spell = Spell::query()->where('person_id', $l['in']->id)->sole();
        srResolve();

        $spell->delete();
        $report = srResolve();

        expect(srMembers($l['scope']))->toBe(srIds($l['competition'], $l['edition'], $l['club']))
            ->and($report->lines())->toBe(['scope_entities: 1 deleted, 3 unchanged', 'puzzle_scopes: nothing']);
    });

    it('adds what a catalogue change brings in on the next run', function () {
        $l = srLeague();
        $club = srScope(ScopeKind::Club, $l['other']);
        srResolve();

        srSpell(srPerson('New at Elsewhere'), $l['other'], 2024, null);
        $report = srResolve();

        expect($report->lines())->toBe(['scope_entities: 1 created, 6 unchanged', 'puzzle_scopes: nothing'])
            ->and(srMembers($club))->toHaveCount(3);
    });
});

describe('puzzle_scopes', function () {
    it('puts a puzzle into a scope when all its person, club and competition links are in it', function () {
        $l = srLeague();
        $inside = srPuzzle([$l['in'], $l['club']], $l['competition']);
        $oneOutside = srPuzzle([$l['in'], $l['club'], $l['out']]);

        $report = srResolve();

        expect(srScopesOf($inside))->toBe([$l['scope']->id])
            ->and(srScopesOf($oneOutside))->toBe([])
            ->and($report->lines())->toBe(['scope_entities: 4 created', 'puzzle_scopes: 1 created']);
    });

    it('ignores nation and stadium links', function () {
        $l = srLeague();
        $puzzle = srPuzzle([$l['in'], $l['nation'], $l['stadium']]);

        srResolve();

        expect(srScopesOf($puzzle))->toBe([$l['scope']->id]);
    });

    it('puts a puzzle with no person, club, national team, competition or edition link into no scope', function () {
        $l = srLeague();
        $nationScope = srScope(ScopeKind::Nation, $l['nation']);
        $onlyNations = srPuzzle([$l['nation'], $l['stadium']]);
        $noLinks = srPuzzle([]);

        srResolve();

        expect(srMembers($nationScope))->toBe([$l['nation']->id])
            ->and(srScopesOf($onlyNations))->toBe([])
            ->and(srScopesOf($noLinks))->toBe([]);
    });

    it('counts the context: a context competition outside the scope keeps the puzzle out', function () {
        $l = srLeague();
        $elsewhere = srQuickfire(srCompetition('Serie A'));
        $here = srQuickfire($l['competition']);
        $withLinks = srPuzzle([$l['in']], srCompetition('La Liga'));

        srResolve();

        expect(srScopesOf($elsewhere))->toBe([])
            ->and(srScopesOf($here))->toBe([$l['scope']->id])
            ->and(srScopesOf($withLinks))->toBe([]);
    });

    it('counts an edition link: an edition context outside an era keeps the puzzle out of it', function () {
        $league = srCompetition('Premier League');
        $early = srEdition($league, '1990-91');
        $inside = srEdition($league, '1995-96');
        $competition = srScope(ScopeKind::Competition, $league);
        $era = srScope(ScopeKind::Era, $league, 1992);
        $earlyPuzzle = srQuickfire($early);
        $insidePuzzle = srQuickfire($inside);

        srResolve();

        expect(srScopesOf($earlyPuzzle))->toBe([$competition->id])
            ->and(srScopesOf($insidePuzzle))->toBe([$competition->id, $era->id]);
    });

    it('counts a national team link: one outside a competition scope keeps the puzzle out', function () {
        $l = srLeague();
        $team = srNationalTeam($l['nation']);
        $puzzle = srPuzzle([$l['in'], $team]);
        $contextOnly = srQuickfire($team);

        srResolve();

        expect(srScopesOf($puzzle))->toBe([])
            ->and(srScopesOf($contextOnly))->toBe([]);
    });

    it('derives rows for puzzles of every status', function () {
        $l = srLeague();
        $puzzles = array_map(fn (PuzzleStatus $status) => srPuzzle([$l['in']], status: $status), PuzzleStatus::cases());

        srResolve();

        foreach ($puzzles as $puzzle) {
            expect(srScopesOf($puzzle))->toBe([$l['scope']->id]);
        }
    });

    it('removes the rows of the puzzles that link a person a catalogue change moved out of the scope', function () {
        $l = srLeague();
        $moved = srPuzzle([$l['in']]);
        $stays = srPuzzle([$l['club']]);
        srResolve();

        Spell::query()->where('person_id', $l['in']->id)->update(['ended_year' => 2019]);
        $report = srResolve();

        expect(srScopesOf($moved))->toBe([])
            ->and(srScopesOf($stays))->toBe([$l['scope']->id])
            ->and($report->lines())->toBe(['scope_entities: 1 deleted, 3 unchanged', 'puzzle_scopes: 1 deleted, 1 unchanged']);
    });

    it('resolves a saved puzzle\'s own rows against the current scope_entities, without a full run', function () {
        $l = srLeague();
        srResolve();

        $puzzle = srPuzzle([$l['in'], $l['club']]);
        expect(srScopesOf($puzzle))->toBe([$l['scope']->id]);

        $solution = $puzzle->solution;
        $solution['pairs'][2]['left']['entity_id'] = $l['out']->id;
        $puzzle->update(['solution' => $solution]);
        expect(srScopesOf($puzzle))->toBe([]);

        $solution['pairs'][2]['left']['entity_id'] = null;
        $puzzle->update(['solution' => $solution]);
        expect(srScopesOf($puzzle))->toBe([$l['scope']->id]);

        $puzzle->update(['context_id' => srCompetition('Serie A')->id]);
        expect(srScopesOf($puzzle))->toBe([]);
    });

});

describe('puzzle_scopes of tagged puzzles', function () {
    it('puts a puzzle into every scope that holds one of its person, club or national team tags', function () {
        $l = srLeague();
        $team = srNationalTeam($l['nation']);
        $nationScope = srScope(ScopeKind::Nation, $l['nation']);
        $elsewhere = srScope(ScopeKind::Club, $l['other']);
        $byPerson = srSteps($l['in'], [$l['in']]);
        $byClub = srSteps($l['club'], [$l['club']]);
        $byTeam = srSteps($team, [$team]);
        $both = srSteps($l['in'], [$l['in'], $l['out']]);

        srResolve();

        expect(srScopesOf($byPerson))->toBe([$l['scope']->id])
            ->and(srScopesOf($byClub))->toBe([$l['scope']->id])
            ->and(srScopesOf($byTeam))->toBe([$nationScope->id])
            ->and(srScopesOf($both))->toBe([$l['scope']->id, $elsewhere->id]);
    });

    it('lets only the tags decide: an answer inside the scope without a tag inside it is not enough', function () {
        $l = srLeague();
        $puzzle = srSteps($l['in'], [$l['out']]);

        srResolve();

        expect(srScopesOf($puzzle))->toBe([]);
    });

    it('puts a competition tag only into that competition\'s own competition scope', function () {
        $l = srLeague();
        $era = srScope(ScopeKind::Era, $l['competition'], 1992);
        $clubScope = srScope(ScopeKind::Club, $l['club']);
        $team = srNationalTeam($l['nation']);
        srEditionTeam($l['edition'], $team);
        $nationScope = srScope(ScopeKind::Nation, $l['nation']);
        $other = srScope(ScopeKind::Competition, srCompetition('Serie A'));
        $puzzle = srSteps($l['competition'], [$l['competition']]);

        srResolve();

        foreach ([$era, $clubScope, $nationScope] as $scope) {
            expect(srMembers($scope))->toContain($l['competition']->id);
        }
        expect(srMembers($other))->not->toContain($l['competition']->id)
            ->and(srScopesOf($puzzle))->toBe([$l['scope']->id]);
    });

    it('never decides by a nation, stadium or edition tag', function () {
        $l = srLeague();
        $nationScope = srScope(ScopeKind::Nation, $l['nation']);
        $undecided = srSteps($l['nation'], [$l['nation'], $l['stadium'], $l['edition']]);
        $decided = srSteps($l['stadium'], [$l['stadium'], $l['nation'], $l['in']]);

        srResolve();

        expect(srMembers($nationScope))->toContain($l['nation']->id)
            ->and(srMembers($l['scope']))->toContain($l['edition']->id)
            ->and(srScopesOf($undecided))->toBe([])
            ->and(srScopesOf($decided))->toBe([$l['scope']->id]);
    });

    it('keeps a tagged puzzle out of every scope its context is outside of', function () {
        $l = srLeague();
        $elsewhere = srScope(ScopeKind::Club, $l['other']);
        $without = srSteps($l['in'], [$l['in'], $l['out']]);
        $inLeague = srSteps($l['in'], [$l['in'], $l['out']], $l['edition']);
        $inNeither = srSteps($l['in'], [$l['in'], $l['out']], srCompetition('Serie A'));
        $contextAlone = srSteps($l['nation'], [$l['nation']], $l['competition']);

        srResolve();

        expect(srScopesOf($without))->toBe([$l['scope']->id, $elsewhere->id])
            ->and(srScopesOf($inLeague))->toBe([$l['scope']->id])
            ->and(srScopesOf($inNeither))->toBe([])
            ->and(srScopesOf($contextAlone))->toBe([]);
    });

    it('keeps a tagged puzzle of another game to the rule over every link', function () {
        $l = srLeague();
        $steps = srSteps($l['in'], [$l['in'], $l['out']]);
        $oneOutside = srQuickfire(null);
        $oneOutside->update(['tags' => srQids($l['in'], $l['out'])]);
        $inside = srQuickfire(null);
        $inside->update(['tags' => srQids($l['in'], $l['competition'])]);

        srResolve();

        expect(srScopesOf($steps))->toBe([$l['scope']->id])
            ->and(srScopesOf($oneOutside))->toBe([])
            ->and(srScopesOf($inside))->toBe([$l['scope']->id]);

        // The save of one puzzle gives the same rows.
        $oneOutside->update(['tags' => srQids($l['in'])]);
        expect(srScopesOf($oneOutside))->toBe([$l['scope']->id]);
        $oneOutside->update(['tags' => srQids($l['in'], $l['out'])]);
        expect(srScopesOf($oneOutside))->toBe([]);
    });

    it('resolves tagged and untagged puzzles side by side, each by its own rule', function () {
        $l = srLeague();
        $tagged = srSteps($l['in'], [$l['in'], $l['out']]);
        $oneOutside = srPuzzle([$l['in'], $l['out']]);
        $inside = srPuzzle([$l['in'], $l['nation']], $l['competition']);

        $report = srResolve();

        expect(srScopesOf($tagged))->toBe([$l['scope']->id])
            ->and(srScopesOf($oneOutside))->toBe([])
            ->and(srScopesOf($inside))->toBe([$l['scope']->id])
            ->and($report->lines())->toBe(['scope_entities: 4 created', 'puzzle_scopes: 2 created']);
    });

    it('resolves a saved tagged puzzle\'s own rows as a full run does', function () {
        $l = srLeague();
        $era = srScope(ScopeKind::Era, $l['competition'], 1992);
        srResolve();

        $person = srSteps($l['in'], [$l['in'], $l['out']]);
        $competition = srSteps($l['competition'], [$l['competition']]);
        $nation = srSteps($l['nation'], [$l['nation'], $l['stadium'], $l['edition']]);
        $outside = srSteps($l['in'], [$l['in']], srCompetition('Serie A'));

        expect(srScopesOf($person))->toBe([$l['scope']->id, $era->id])
            ->and(srScopesOf($competition))->toBe([$l['scope']->id])
            ->and(srScopesOf($nation))->toBe([])
            ->and(srScopesOf($outside))->toBe([])
            ->and(srResolve()->lines())->toBe(['scope_entities: 8 unchanged', 'puzzle_scopes: 3 unchanged']);

        $person->update(['tags' => srQids($l['out'])]);
        expect(srScopesOf($person))->toBe([]);

        $competition->update(['tags' => srQids($l['competition'], $l['in'])]);
        expect(srScopesOf($competition))->toBe([$l['scope']->id, $era->id])
            ->and(srResolve()->changed())->toBeFalse();
    });
});
