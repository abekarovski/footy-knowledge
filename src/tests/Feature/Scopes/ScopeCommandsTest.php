<?php

use App\Catalogue\EntityWriter;
use App\Enums\EntityKind;
use App\Enums\ScopeKind;
use App\Enums\SpellRole;
use App\Models\Entity;
use App\Models\Puzzle;
use App\Models\Scope;
use App\Models\Spell;
use Database\Seeders\ScopeSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\CatalogueFixture;
use Tests\Fixtures\ContentPackFixture;

// scopes:resolve, and content:sync, catalogue:sync and db:seed resolve the scopes after a sync that wrote. Scopes are
// created here directly, so these tests don't depend on the content pack's scopes.json.

// The live pack's hand-written files: no test here reads a generated item, and each sync would load them.
beforeEach(function () {
    config(['content.path' => ContentPackFixture::liveWithoutGenerated()]);
});

afterEach(function () {
    CatalogueFixture::cleanup();
    ContentPackFixture::cleanup();
});

function scClubScope(Entity $club): Scope
{
    return Scope::query()->create(['slug' => 'club-scope', 'name' => 'Club scope', 'kind' => ScopeKind::Club, 'entity_id' => $club->id]);
}

/** @return list<int> */
function scMembers(Scope $scope): array
{
    return DB::table('scope_entities')->where('scope_id', $scope->id)->orderBy('entity_id')->pluck('entity_id')->all();
}

/** @return array{scope_entities: int, puzzle_scopes: int} */
function scCounts(): array
{
    return ['scope_entities' => DB::table('scope_entities')->count(), 'puzzle_scopes' => DB::table('puzzle_scopes')->count()];
}

it('scopes:resolve resolves every scope and prints the report', function () {
    $club = app(EntityWriter::class)->create(EntityKind::Club, 'Ajax');
    $person = app(EntityWriter::class)->create(EntityKind::Person, 'Ajax player');
    Spell::query()->create(['person_id' => $person->id, 'team_id' => $club->id, 'team_kind' => EntityKind::Club, 'role' => SpellRole::Player]);
    $scope = scClubScope($club);

    $this->artisan('scopes:resolve')
        ->expectsOutputToContain('Scopes resolved:')
        ->expectsOutputToContain('scope_entities: 2 created')
        ->expectsOutputToContain('puzzle_scopes: nothing')
        ->assertSuccessful();
    $this->artisan('scopes:resolve')
        ->expectsOutputToContain('scope_entities: 2 unchanged')
        ->assertSuccessful();

    expect(scMembers($scope))->toBe([$club->id, $person->id]);
});

it('content:sync resolves the scopes after a sync, and --dry-run never does', function () {
    $pack = ContentPackFixture::make();
    $this->artisan('content:sync', ['--path' => $pack])->assertSuccessful();
    // The answer of the fixture's Step by Step puzzle.
    $club = Entity::query()->where('wikidata_qid', 'Q700001')->sole();
    $puzzle = Puzzle::query()->whereRelation('entityLinks', 'entity_id', $club->id)->sole();
    $scope = scClubScope($club);

    $this->artisan('content:sync', ['--path' => $pack, '--dry-run' => true])
        ->doesntExpectOutputToContain('scope_entities')
        ->assertSuccessful();
    expect(scCounts())->toBe(['scope_entities' => 0, 'puzzle_scopes' => 0]);

    $this->artisan('content:sync', ['--path' => $pack])
        ->expectsOutputToContain('scope_entities: 1 created')
        ->expectsOutputToContain('puzzle_scopes: 1 created')
        ->assertSuccessful();

    expect(scMembers($scope))->toBe([$club->id])
        ->and(DB::table('puzzle_scopes')->where('scope_id', $scope->id)->pluck('puzzle_id')->all())->toBe([$puzzle->id]);
});

it('catalogue:sync resolves the scopes after a sync, and --dry-run never does', function () {
    $snapshot = CatalogueFixture::make();
    $this->artisan('catalogue:sync', ['--path' => $snapshot])->assertSuccessful();
    $club = Entity::query()->whereKey(Spell::query()->where('team_kind', EntityKind::Club)->value('team_id'))->sole();
    $people = Spell::query()->where('team_id', $club->id)->distinct()->orderBy('person_id')->pluck('person_id')->all();
    $scope = scClubScope($club);

    $this->artisan('catalogue:sync', ['--path' => $snapshot, '--dry-run' => true])
        ->doesntExpectOutputToContain('scope_entities')
        ->assertSuccessful();
    expect(scCounts())->toBe(['scope_entities' => 0, 'puzzle_scopes' => 0]);

    // The snapshot is the one the first sync recorded, so only --force syncs it again (catalogue:sync skips an
    // unchanged snapshot, tests/Feature/Catalogue/CatalogueSyncSkipTest.php).
    $this->artisan('catalogue:sync', ['--path' => $snapshot, '--force' => true])
        ->expectsOutputToContain('scope_entities: '.(count($people) + 1).' created')
        ->expectsOutputToContain('puzzle_scopes: nothing')
        ->assertSuccessful();

    $expected = [$club->id, ...$people];
    sort($expected);
    expect($people)->not->toBe([])
        ->and(scMembers($scope))->toBe($expected);
});

it('ScopeSeeder resolves the scopes and db:seed runs it after the syncs', function () {
    $club = app(EntityWriter::class)->create(EntityKind::Club, 'Seeded scope club');
    $scope = scClubScope($club);

    $this->artisan('db:seed', ['--class' => ScopeSeeder::class, '--force' => true])
        ->expectsOutputToContain('scope_entities: 1 created')
        ->assertSuccessful();
    expect(scMembers($scope))->toBe([$club->id]);

    // db:seed also syncs the live pack, whose scopes.json brings more scopes: each of them gets resolved too.
    $this->artisan('db:seed', ['--force' => true])
        ->expectsOutputToContain('scope_entities:')
        ->expectsOutputToContain('puzzle_scopes:')
        ->assertSuccessful();

    expect(scMembers($scope))->toBe([$club->id]);
    foreach (Scope::query()->get() as $seeded) {
        expect(scMembers($seeded))->toContain($seeded->entity_id);
    }
});
