<?php

use App\Catalogue\EntityWriter;
use App\Enums\AliasType;
use App\Enums\EntityKind;
use App\Models\Club;
use App\Models\Entity;
use App\Models\EntityAlias;
use Illuminate\Support\Facades\DB;

/**
 * The entity's aliases as [alias, type], sorted by alias.
 *
 * @return list<array{string, string}>
 */
function syncedAliases(Entity $entity): array
{
    return $entity->aliases()->orderBy('alias')->get()
        ->map(fn (EntityAlias $a) => [$a->alias, $a->type->value])->values()->all();
}

it('creates a missing entity with its QID, child row, name alias and aliases', function () {
    $entity = app(EntityWriter::class)->syncByQid(EntityKind::Club, 'Q81888', 'Ajax', [
        ['alias' => 'AFC Ajax', 'type' => AliasType::Spelling],
        ['alias' => 'Godenzonen', 'type' => AliasType::Nickname],
    ]);

    expect($entity->wikidata_qid)->toBe('Q81888')
        ->and($entity->kind)->toBe(EntityKind::Club)
        ->and($entity->name)->toBe('Ajax')
        ->and(Club::query()->whereKey($entity->id)->exists())->toBeTrue()
        ->and(syncedAliases($entity))->toBe([['AFC Ajax', 'spelling'], ['Ajax', 'name'], ['Godenzonen', 'nickname']]);
});

it('throws when the QID exists with a different kind', function () {
    app(EntityWriter::class)->syncByQid(EntityKind::Club, 'Q81888', 'Ajax', []);

    expect(fn () => app(EntityWriter::class)->syncByQid(EntityKind::Person, 'Q81888', 'Ajax', []))
        ->toThrow(RuntimeException::class, 'Q81888 is a club, not a person');
    expect(Entity::query()->count())->toBe(1);
});

it('matches an existing wikidata_qid first', function () {
    $byQid = app(EntityWriter::class)->syncByQid(EntityKind::Person, 'Q1835', 'Zinedine Zidane', []);
    // Another row with the same kind and name but no QID is not the one the QID points at.
    $other = app(EntityWriter::class)->create(EntityKind::Person, 'Zinedine Zidane');

    $again = app(EntityWriter::class)->syncByQid(EntityKind::Person, 'Q1835', 'Zinedine Zidane', []);

    expect($again->id)->toBe($byQid->id)
        ->and($other->fresh()?->wikidata_qid)->toBeNull()
        ->and(Entity::query()->count())->toBe(2);
});

it('adopts a row with no QID and the same kind and name instead of creating a duplicate', function () {
    $prototype = app(EntityWriter::class)->findOrCreate(EntityKind::Person, 'Luka Modrić', aliases: ['modric']);
    app(EntityWriter::class)->create(EntityKind::Club, 'Luka Modrić');

    $synced = app(EntityWriter::class)->syncByQid(EntityKind::Person, 'Q483', 'Luka Modrić', [['alias' => 'Modrić', 'type' => AliasType::Short]]);

    expect($synced->id)->toBe($prototype->id)
        ->and($synced->fresh()?->wikidata_qid)->toBe('Q483')
        ->and(Entity::query()->where('kind', EntityKind::Person)->count())->toBe(1)
        ->and(syncedAliases($synced))->toBe([['Luka Modrić', 'name'], ['Modrić', 'short']]);
});

it('renames the entity and its single name alias', function () {
    $entity = app(EntityWriter::class)->syncByQid(EntityKind::Club, 'Q81888', 'Ajax', [['alias' => 'AFC Ajax', 'type' => AliasType::Spelling]]);

    // The new name was an alias before: it becomes the name alias, not a second row with the same norm.
    $renamed = app(EntityWriter::class)->syncByQid(EntityKind::Club, 'Q81888', 'AFC Ajax', [['alias' => 'Ajax', 'type' => AliasType::Short]]);

    expect($renamed->id)->toBe($entity->id)
        ->and($renamed->fresh()?->name)->toBe('AFC Ajax')
        ->and($renamed->aliases()->where('type', AliasType::Name)->count())->toBe(1)
        ->and(syncedAliases($renamed))->toBe([['AFC Ajax', 'name'], ['Ajax', 'short']]);
});

it('adds missing aliases, deletes the ones no longer given and never deletes the name alias', function () {
    $entity = app(EntityWriter::class)->syncByQid(EntityKind::Person, 'Q1835', 'Zinedine Zidane', [
        ['alias' => 'Zidane', 'type' => AliasType::Short],
        ['alias' => 'Zizou', 'type' => AliasType::Nickname],
    ]);

    app(EntityWriter::class)->syncByQid(EntityKind::Person, 'Q1835', 'Zinedine Zidane', [
        ['alias' => 'Zizou', 'type' => AliasType::Nickname],
        ['alias' => 'Yazid', 'type' => AliasType::Nickname],
    ]);
    expect(syncedAliases($entity))->toBe([['Yazid', 'nickname'], ['Zinedine Zidane', 'name'], ['Zizou', 'nickname']]);

    app(EntityWriter::class)->syncByQid(EntityKind::Person, 'Q1835', 'Zinedine Zidane', []);
    expect(syncedAliases($entity))->toBe([['Zinedine Zidane', 'name']]);
});

it('updates the type and spelling of an alias that is still given', function () {
    $entity = app(EntityWriter::class)->syncByQid(EntityKind::Person, 'Q1835', 'Zinedine Zidane', [['alias' => 'zizou', 'type' => AliasType::Short]]);

    app(EntityWriter::class)->syncByQid(EntityKind::Person, 'Q1835', 'Zinedine Zidane', [['alias' => 'Zizou', 'type' => AliasType::Nickname]]);

    expect(syncedAliases($entity))->toBe([['Zinedine Zidane', 'name'], ['Zizou', 'nickname']]);
});

it('writes nothing when the entity is already in sync', function () {
    $aliases = [['alias' => 'Zizou', 'type' => AliasType::Nickname]];
    app(EntityWriter::class)->syncByQid(EntityKind::Person, 'Q1835', 'Zinedine Zidane', $aliases);

    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });
    app(EntityWriter::class)->syncByQid(EntityKind::Person, 'Q1835', 'Zinedine Zidane', $aliases);

    expect($writes)->toBe([]);
});
