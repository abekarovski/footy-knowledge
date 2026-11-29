<?php

use App\Catalogue\EntityWriter;
use App\Enums\CompetitionType;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\PuzzleSource;
use App\Enums\RoundSetKind;
use App\Enums\ScopeKind;
use App\Models\Edition;
use App\Models\Entity;
use App\Models\Honour;
use App\Models\Puzzle;
use App\Models\RoundSet;
use App\Models\Scope;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function scopeCompetition(string $name = 'Premier League'): Entity
{
    return app(EntityWriter::class)->create(EntityKind::Competition, $name, ['type' => CompetitionType::League]);
}

function scopeOf(Entity $anchor, ScopeKind $kind = ScopeKind::Competition, string $slug = 'premier-league'): Scope
{
    return Scope::query()->create(['slug' => $slug, 'name' => 'Premier League', 'kind' => $kind, 'entity_id' => $anchor->id]);
}

function scopeQuickfirePuzzle(): Puzzle
{
    return Puzzle::query()->create([
        'game' => Game::Quickfire, 'source' => PuzzleSource::Authored,
        'content' => ['question' => 'Who won Euro 2016?', 'options' => ['France', 'Germany', 'Spain', 'Portugal']],
        'solution' => ['answer_index' => 3],
    ]);
}

it('has exactly the scope kinds competition, nation, club and era, each with its anchor kind', function () {
    expect(array_map(fn (ScopeKind $k) => $k->value, ScopeKind::cases()))->toBe(['competition', 'nation', 'club', 'era'])
        ->and(array_map(fn (ScopeKind $k) => $k->anchorKind(), ScopeKind::cases()))
        ->toBe([EntityKind::Competition, EntityKind::Nation, EntityKind::Club, EntityKind::Competition]);
});

it('casts the scope kind and stores the anchor kind the database derives from it', function () {
    $scope = scopeOf(scopeCompetition(), ScopeKind::Era, 'pl-since-1992');
    $scope->update(['from_year' => 1992]);

    $scope = Scope::query()->findOrFail($scope->id);
    expect($scope->kind)->toBe(ScopeKind::Era)
        ->and($scope->from_year)->toBe(1992)
        ->and($scope->to_year)->toBeNull()
        ->and($scope->entity?->name)->toBe('Premier League')
        ->and(DB::table('scopes')->where('id', $scope->id)->value('anchor_kind'))->toBe('competition');
});

it('refuses a scope whose anchor is not of the kind its scope kind needs', function (ScopeKind $kind, EntityKind $anchor) {
    $entity = match ($anchor) {
        EntityKind::Competition => scopeCompetition(),
        default => app(EntityWriter::class)->create($anchor, 'Anchor'),
    };

    expect(fn () => scopeOf($entity, $kind))->toThrow(QueryException::class, 'foreign key constraint fails');
})->with([
    'nation on a club' => [ScopeKind::Nation, EntityKind::Club],
    'competition on a nation' => [ScopeKind::Competition, EntityKind::Nation],
    'era on a club' => [ScopeKind::Era, EntityKind::Club],
    'club on a competition' => [ScopeKind::Club, EntityKind::Competition],
]);

it('refuses a scope of an unknown kind', function () {
    $competition = scopeCompetition();

    expect(fn () => DB::table('scopes')->insert(['slug' => 'x', 'name' => 'X', 'kind' => 'league', 'entity_id' => $competition->id]))
        ->toThrow(QueryException::class);
});

it('refuses a second scope with the same slug', function () {
    scopeOf(scopeCompetition());

    expect(fn () => scopeOf(scopeCompetition('Other League')))->toThrow(QueryException::class, 'Duplicate entry');
});

it('refuses a second scope_entities row for the same scope and entity', function () {
    $competition = scopeCompetition();
    $scope = scopeOf($competition);
    DB::table('scope_entities')->insert(['scope_id' => $scope->id, 'entity_id' => $competition->id]);

    expect(fn () => DB::table('scope_entities')->insert(['scope_id' => $scope->id, 'entity_id' => $competition->id]))
        ->toThrow(QueryException::class, 'Duplicate entry');
});

it('refuses a second puzzle_scopes row for the same puzzle and scope', function () {
    $scope = scopeOf(scopeCompetition());
    $puzzle = scopeQuickfirePuzzle();
    DB::table('puzzle_scopes')->insert(['puzzle_id' => $puzzle->id, 'scope_id' => $scope->id]);

    expect(fn () => DB::table('puzzle_scopes')->insert(['puzzle_id' => $puzzle->id, 'scope_id' => $scope->id]))
        ->toThrow(QueryException::class, 'Duplicate entry');
});

it('reads the entities and puzzles of a scope', function () {
    $competition = scopeCompetition();
    $scope = scopeOf($competition);
    $puzzle = scopeQuickfirePuzzle();
    DB::table('scope_entities')->insert(['scope_id' => $scope->id, 'entity_id' => $competition->id]);
    DB::table('puzzle_scopes')->insert(['puzzle_id' => $puzzle->id, 'scope_id' => $scope->id]);

    expect($scope->entities()->pluck('entities.id')->all())->toBe([$competition->id])
        ->and($scope->puzzles()->pluck('puzzles.id')->all())->toBe([$puzzle->id]);
});

it('refuses a squad whose person is not a person', function () {
    $writer = app(EntityWriter::class);
    $edition = $writer->create(EntityKind::Edition, '2022-23 Premier League', ['competition_id' => scopeCompetition()->id, 'season' => '2022-23']);
    $club = $writer->create(EntityKind::Club, 'Arsenal');
    $other = $writer->create(EntityKind::Club, 'Chelsea');
    DB::table('edition_teams')->insert(['edition_id' => $edition->id, 'team_id' => $club->id, 'team_kind' => 'club']);

    expect(fn () => DB::table('squads')->insert(['edition_id' => $edition->id, 'team_id' => $club->id, 'team_kind' => 'club', 'person_id' => $other->id]))
        ->toThrow(QueryException::class, 'foreign key constraint fails');
});

it('refuses an edition whose competition is not a competition', function () {
    $club = app(EntityWriter::class)->create(EntityKind::Club, 'Arsenal');

    expect(fn () => app(EntityWriter::class)->create(EntityKind::Edition, '2022 Arsenal', ['competition_id' => $club->id, 'season' => '2022']))
        ->toThrow(QueryException::class, 'foreign key constraint fails')
        ->and(Edition::query()->count())->toBe(0);
});

it('refuses a second edition of a competition in the same season', function () {
    $competition = scopeCompetition();
    $writer = app(EntityWriter::class);
    $writer->create(EntityKind::Edition, '2022-23 Premier League', ['competition_id' => $competition->id, 'season' => '2022-23']);

    expect(fn () => $writer->create(EntityKind::Edition, 'Premier League 2022-23', ['competition_id' => $competition->id, 'season' => '2022-23']))
        ->toThrow(QueryException::class, 'Duplicate entry');
});

it('keeps honours per edition and winner, without season or competition_id', function () {
    $competition = scopeCompetition();
    $edition = app(EntityWriter::class)->create(EntityKind::Edition, '2022-23 Premier League', ['competition_id' => $competition->id, 'season' => '2022-23']);
    $city = app(EntityWriter::class)->create(EntityKind::Club, 'Manchester City');
    $honour = Honour::query()->create(['edition_id' => $edition->id, 'winner_id' => $city->id]);

    expect(Schema::hasColumn('honours', 'edition_id'))->toBeTrue()
        ->and(Schema::hasColumn('honours', 'season'))->toBeFalse()
        ->and(Schema::hasColumn('honours', 'competition_id'))->toBeFalse()
        ->and($honour->edition?->season)->toBe('2022-23')
        ->and($honour->edition?->competition?->entity_id)->toBe($competition->id)
        ->and($honour->winner?->id)->toBe($city->id)
        ->and(fn () => Honour::query()->create(['edition_id' => $edition->id, 'winner_id' => $city->id]))
        ->toThrow(QueryException::class, 'Duplicate entry');
});

it('stores a round set without a scope, with a scope, and never with an unknown one', function () {
    $scope = scopeOf(scopeCompetition());

    $plain = RoundSet::query()->create(['kind' => RoundSetKind::Solo]);
    $scoped = RoundSet::query()->create(['kind' => RoundSetKind::Solo, 'scope_id' => $scope->id]);

    expect($plain->fresh()?->scope_id)->toBeNull()
        ->and($scoped->fresh()?->scope?->slug)->toBe('premier-league')
        ->and(fn () => RoundSet::query()->create(['kind' => RoundSetKind::Solo, 'scope_id' => 999_999]))
        ->toThrow(QueryException::class, 'foreign key constraint fails');
});
