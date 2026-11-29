<?php

use App\Catalogue\EntityWriter;
use App\Enums\AliasType;
use App\Enums\CompetitionType;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\PuzzleSource;
use App\Enums\SpellRole;
use App\Models\Club;
use App\Models\Edition;
use App\Models\Entity;
use App\Models\EntityAlias;
use App\Models\Person;
use App\Models\Puzzle;
use App\Models\Spell;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function writer(): EntityWriter
{
    return app(EntityWriter::class);
}

it('creates the entity, its child row and its name alias together', function () {
    $zidane = writer()->create(EntityKind::Person, 'Zinedine Zidane', ['foot' => 'right'], ['zizou', ['alias' => 'Zidane', 'type' => AliasType::Short], 'ZINEDINE  zidane!']);

    expect($zidane->details())->toBeInstanceOf(Person::class)
        ->and($zidane->details()?->getAttribute('foot'))->toBe('right')
        ->and(DB::table('people')->where('entity_id', $zidane->id)->value('kind'))->toBe('person')
        ->and($zidane->aliases()->orderBy('id')->get()->map(fn (EntityAlias $a) => [$a->alias, $a->alias_norm, $a->type])->all())->toBe([
            ['Zinedine Zidane', 'zinedine zidane', AliasType::Name],
            ['zizou', 'zizou', AliasType::Nickname],
            ['Zidane', 'zidane', AliasType::Short],
        ]);
});

it('leaves no rows when any insert of the entity fails', function () {
    expect(fn () => writer()->create(EntityKind::Person, 'Nobody', ['nation_id' => 999_999]))
        ->toThrow(QueryException::class, 'foreign key constraint fails');

    expect(Entity::query()->count())->toBe(0)
        ->and(Person::query()->count())->toBe(0)
        ->and(EntityAlias::query()->count())->toBe(0);
});

it('finds an existing entity and merges new aliases into it', function () {
    $first = writer()->findOrCreate(EntityKind::Person, 'Antoine Griezmann');
    $again = writer()->findOrCreate(EntityKind::Person, 'Antoine Griezmann', aliases: ['griezmann', 'Antoine Griezmann']);

    expect($again->id)->toBe($first->id)
        ->and(Entity::query()->count())->toBe(1)
        ->and($again->aliases()->pluck('alias_norm')->sort()->values()->all())->toBe(['antoine griezmann', 'griezmann']);
});

it('refuses a child row that points at an entity of another kind', function () {
    $ajax = writer()->create(EntityKind::Club, 'Ajax');

    expect(fn () => DB::table('people')->insert(['entity_id' => $ajax->id]))
        ->toThrow(QueryException::class, 'foreign key constraint fails');
});

it('refuses to delete an entity that has a child row', function () {
    $ajax = writer()->create(EntityKind::Club, 'Ajax');

    expect(fn () => DB::table('entities')->where('id', $ajax->id)->delete())
        ->toThrow(QueryException::class, 'foreign key constraint fails');
});

it('refuses to delete an entity that has an alias', function () {
    // Bare entity without a child row, so only the alias holds it.
    $entity = Entity::query()->create(['kind' => EntityKind::Club, 'name' => 'Ajax']);
    EntityAlias::query()->create(['entity_id' => $entity->id, 'alias' => 'Ajax', 'alias_norm' => 'ajax', 'type' => AliasType::Name]);

    expect(fn () => DB::table('entities')->where('id', $entity->id)->delete())
        ->toThrow(QueryException::class, 'foreign key constraint fails');
});

it('refuses to delete an entity a puzzle uses', function () {
    $entity = Entity::query()->create(['kind' => EntityKind::Person, 'name' => 'Zinedine Zidane']);
    Puzzle::query()->create([
        'game' => Game::StepByStep, 'source' => PuzzleSource::Authored,
        'content' => ['steps' => array_fill(0, 7, 'clue')],
        'solution' => ['answer' => ['text' => 'Zinedine Zidane', 'entity_id' => $entity->id], 'extra_aliases' => []],
    ]);

    expect(DB::table('puzzle_entities')->where('entity_id', $entity->id)->count())->toBe(1)
        ->and(fn () => DB::table('entities')->where('id', $entity->id)->delete())
        ->toThrow(QueryException::class, 'foreign key constraint fails');
});

it('refuses to delete a person who has a spell', function () {
    $person = writer()->create(EntityKind::Person, 'Luka Modrić');
    $club = writer()->create(EntityKind::Club, 'Tottenham');
    Spell::query()->create(['person_id' => $person->id, 'team_id' => $club->id, 'team_kind' => EntityKind::Club, 'role' => SpellRole::Player]);

    expect(fn () => DB::table('people')->where('entity_id', $person->id)->delete())
        ->toThrow(QueryException::class, 'foreign key constraint fails')
        ->and(Club::query()->count())->toBe(1);
});

it('creates an edition entity with its child row, name alias and the years of its season', function () {
    $league = writer()->create(EntityKind::Competition, 'Premier League', ['type' => CompetitionType::League]);
    $england = writer()->create(EntityKind::Nation, 'England');

    $edition = writer()->create(EntityKind::Edition, '1999-00 Premier League', [
        'competition_id' => $league->id, 'season' => '1999-00', 'host_nation_id' => $england->id,
        'started_on' => '1999-08-07', 'ended_on' => '2000-05-14',
    ]);

    $details = $edition->details();
    expect($details)->toBeInstanceOf(Edition::class)
        ->and(DB::table('editions')->where('entity_id', $edition->id)->value('kind'))->toBe('edition')
        ->and($details?->getAttribute('first_year'))->toBe(1999)
        ->and($details?->getAttribute('last_year'))->toBe(2000)
        ->and($details?->getAttribute('started_on')?->format('Y-m-d'))->toBe('1999-08-07')
        ->and(Edition::query()->findOrFail($edition->id)->competition?->entity_id)->toBe($league->id)
        ->and(Edition::query()->findOrFail($edition->id)->hostNation?->entity_id)->toBe($england->id)
        ->and($edition->aliases()->pluck('alias')->all())->toBe(['1999-00 Premier League']);

    // A new season moves the years with it.
    $details?->update(['season' => '2003']);
    expect(Edition::query()->findOrFail($edition->id)->only(['first_year', 'last_year']))->toBe(['first_year' => 2003, 'last_year' => 2003]);
});

it('refuses an edition whose season it cannot read', function () {
    $league = writer()->create(EntityKind::Competition, 'Premier League', ['type' => CompetitionType::League]);

    expect(fn () => writer()->create(EntityKind::Edition, 'Premier League 2022/23', ['competition_id' => $league->id, 'season' => '2022/23']))
        ->toThrow(InvalidArgumentException::class)
        ->and(Edition::query()->count())->toBe(0);
});
