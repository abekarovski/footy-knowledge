<?php

use App\Catalogue\EntityWriter;
use App\Enums\AliasType;
use App\Enums\CompetitionType;
use App\Enums\EntityKind;
use App\Enums\Position;
use App\Enums\SpellRole;
use App\Enums\TeamGender;
use App\Models\Club;
use App\Models\ClubStadium;
use App\Models\Competition;
use App\Models\Entity;
use App\Models\EntityAlias;
use App\Models\Person;
use App\Models\Spell;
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

it('creates a competition with its type, updates a changed type and writes nothing when it is equal', function () {
    $writer = app(EntityWriter::class);
    $entity = $writer->syncByQid(EntityKind::Competition, 'Q19317', 'FIFA World Cup', [], ['type' => CompetitionType::International]);

    expect(Competition::query()->findOrFail($entity->id)->type)->toBe(CompetitionType::International);

    $writer->syncByQid(EntityKind::Competition, 'Q19317', 'FIFA World Cup', [], ['type' => CompetitionType::Cup]);
    expect(Competition::query()->findOrFail($entity->id)->type)->toBe(CompetitionType::Cup);

    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });
    $writer->syncByQid(EntityKind::Competition, 'Q19317', 'FIFA World Cup', [], ['type' => CompetitionType::Cup]);

    expect($writes)->toBe([])
        ->and(Competition::query()->count())->toBe(1);
});

it('gives the child columns to a stored row without a QID that it adopts', function () {
    $writer = app(EntityWriter::class);
    $stored = $writer->create(EntityKind::Competition, 'Ballon d\'Or', ['type' => CompetitionType::Cup]);

    $synced = $writer->syncByQid(EntityKind::Competition, 'Q166177', 'Ballon d\'Or', [], ['type' => CompetitionType::Award]);

    expect($synced->id)->toBe($stored->id)
        ->and(Competition::query()->findOrFail($stored->id)->type)->toBe(CompetitionType::Award);
});

/**
 * Collects the SQL of every insert, update and delete run from now on.
 *
 * @return ArrayObject<int, string>
 */
function recordWrites(): ArrayObject
{
    $writes = new ArrayObject;
    DB::listen(function ($query) use ($writes) {
        if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    return $writes;
}

it('refuses a name or alias whose norm() is longer than entity_aliases.alias_norm before any write', function (Closure $write, string $error) {
    $writer = app(EntityWriter::class);
    $entity = $writer->syncByQid(EntityKind::Club, 'Q81888', 'Ajax', [['alias' => 'AFC Ajax', 'type' => AliasType::Spelling]]);
    $writes = recordWrites();
    // 76 characters, 152 after norm() (ß becomes ss).
    $long = str_repeat('ß', 76);

    expect(fn () => $write($writer, $long))->toThrow(InvalidArgumentException::class, str_replace('{long}', $long, $error));

    expect($writes->getArrayCopy())->toBe([])
        ->and(Entity::query()->count())->toBe(1)
        ->and(EntityAlias::query()->count())->toBe(2)
        ->and(syncedAliases($entity))->toBe([['AFC Ajax', 'spelling'], ['Ajax', 'name']]);
})->with([
    'create(), name' => [
        fn (EntityWriter $writer, string $long) => $writer->create(EntityKind::Club, $long),
        'the name "{long}" is 152 characters long after TextNormalizer::norm(), more than 150 (entity_aliases.alias_norm).',
    ],
    'create(), alias' => [
        fn (EntityWriter $writer, string $long) => $writer->create(EntityKind::Club, 'PSV', aliases: [['alias' => $long, 'type' => AliasType::Nickname]]),
        'the alias "{long}" of "PSV" is 152 characters long after TextNormalizer::norm(), more than 150 (entity_aliases.alias_norm).',
    ],
    'findOrCreate(), new entity' => [
        fn (EntityWriter $writer, string $long) => $writer->findOrCreate(EntityKind::Club, $long),
        'the name "{long}" is 152 characters long after TextNormalizer::norm(), more than 150 (entity_aliases.alias_norm).',
    ],
    'findOrCreate(), alias of an existing entity' => [
        fn (EntityWriter $writer, string $long) => $writer->findOrCreate(EntityKind::Club, 'Ajax', aliases: ['Godenzonen', $long]),
        'the alias "{long}" of "Ajax" is 152 characters long after TextNormalizer::norm(), more than 150 (entity_aliases.alias_norm).',
    ],
    'syncByQid(), new name' => [
        fn (EntityWriter $writer, string $long) => $writer->syncByQid(EntityKind::Club, 'Q81888', $long, []),
        'Q81888: the name "{long}" is 152 characters long after TextNormalizer::norm(), more than 150 (entity_aliases.alias_norm).',
    ],
    'syncByQid(), alias of an existing entity' => [
        fn (EntityWriter $writer, string $long) => $writer->syncByQid(EntityKind::Club, 'Q81888', 'Ajax', [['alias' => $long, 'type' => AliasType::Nickname]]),
        'Q81888: the alias "{long}" of "Ajax" is 152 characters long after TextNormalizer::norm(), more than 150 (entity_aliases.alias_norm).',
    ],
    'syncByQid(), alias of a new entity' => [
        fn (EntityWriter $writer, string $long) => $writer->syncByQid(EntityKind::Club, 'Q1', 'PSV', ['Boeren', $long]),
        'Q1: the alias "{long}" of "PSV" is 152 characters long after TextNormalizer::norm(), more than 150 (entity_aliases.alias_norm).',
    ],
]);

it('takes a name and alias whose norm() is exactly as long as entity_aliases.alias_norm', function () {
    $writer = app(EntityWriter::class);
    // 75 characters, 150 after norm().
    $name = str_repeat('ß', 75);
    $alias = str_repeat('æ', 75);

    $created = $writer->create(EntityKind::Club, $name, aliases: [$alias]);
    $found = $writer->findOrCreate(EntityKind::Stadium, 'Fixture Park');
    $writer->findOrCreate(EntityKind::Stadium, 'Fixture Park', aliases: [$alias]);
    $synced = $writer->syncByQid(EntityKind::Person, 'Q1835', $name, [['alias' => $alias, 'type' => AliasType::Nickname]]);
    $writer->syncByQid(EntityKind::Person, 'Q1835', $name, [['alias' => $alias, 'type' => AliasType::Short]]);

    expect($created->aliases()->orderBy('alias_norm')->pluck('alias_norm')->all())->toBe([str_repeat('ae', 75), str_repeat('ss', 75)])
        ->and(syncedAliases($found))->toEqualCanonicalizing([['Fixture Park', 'name'], [$alias, 'nickname']])
        ->and(syncedAliases($synced))->toEqualCanonicalizing([[$name, 'name'], [$alias, 'short']]);
});

// syncCatalogue(), replaceSpells(), replaceClubStadiums(): the writes of catalogue:sync.

it('syncCatalogue creates a missing entity with its QID, child columns and only the name alias', function () {
    $nation = app(EntityWriter::class)->syncCatalogue(EntityKind::Nation, 'Q414', 'Argentina', ['fifa_code' => 'ARG'], false);
    $person = app(EntityWriter::class)->syncCatalogue(EntityKind::Person, 'Q615', 'Lionel Messi', [
        'born_on' => '1987-06-24', 'nation_id' => $nation->id, 'position' => Position::Forward,
    ], true);

    $row = Person::query()->findOrFail($person->id);
    expect($person->wikidata_qid)->toBe('Q615')
        ->and($person->kind)->toBe(EntityKind::Person)
        ->and($row->born_on?->format('Y-m-d'))->toBe('1987-06-24')
        ->and($row->nation_id)->toBe($nation->id)
        ->and($row->position)->toBe(Position::Forward)
        ->and(syncedAliases($person))->toBe([['Lionel Messi', 'name']])
        ->and($nation->nation?->fifa_code)->toBe('ARG');
});

it('syncCatalogue updates the child columns and, with keepName, never the name or aliases', function () {
    $entity = app(EntityWriter::class)->syncByQid(EntityKind::Club, 'Q8682', 'Real Madrid', [['alias' => 'Los Blancos', 'type' => AliasType::Nickname]]);

    $synced = app(EntityWriter::class)->syncCatalogue(EntityKind::Club, 'Q8682', 'Real Madrid CF', ['city' => 'Madrid', 'founded_year' => 1902], true);

    expect($synced->id)->toBe($entity->id)
        ->and($synced->fresh()?->name)->toBe('Real Madrid')
        ->and(syncedAliases($synced))->toBe([['Los Blancos', 'nickname'], ['Real Madrid', 'name']])
        ->and(Club::query()->findOrFail($entity->id)->only(['city', 'founded_year']))->toBe(['city' => 'Madrid', 'founded_year' => 1902]);
});

it('syncCatalogue without keepName renames the entity and its name alias, dropping another alias with the new norm', function () {
    $entity = app(EntityWriter::class)->syncByQid(EntityKind::Club, 'Q81888', 'Ajax', [
        ['alias' => 'AFC Ajax', 'type' => AliasType::Spelling],
        ['alias' => 'Godenzonen', 'type' => AliasType::Nickname],
    ]);

    app(EntityWriter::class)->syncCatalogue(EntityKind::Club, 'Q81888', 'AFC Ajax', [], false);

    expect($entity->fresh()?->name)->toBe('AFC Ajax')
        ->and(syncedAliases($entity))->toBe([['AFC Ajax', 'name'], ['Godenzonen', 'nickname']]);
});

it('syncCatalogue writes nothing when the entity is already in line', function () {
    app(EntityWriter::class)->syncCatalogue(EntityKind::Club, 'Q81888', 'AFC Ajax', ['city' => 'Amsterdam'], false);

    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });
    app(EntityWriter::class)->syncCatalogue(EntityKind::Club, 'Q81888', 'AFC Ajax', ['city' => 'Amsterdam'], false);

    expect($writes)->toBe([]);
});

it('syncCatalogue throws when the QID belongs to another kind', function () {
    app(EntityWriter::class)->syncCatalogue(EntityKind::Club, 'Q81888', 'AFC Ajax', [], false);

    expect(fn () => app(EntityWriter::class)->syncCatalogue(EntityKind::Stadium, 'Q81888', 'AFC Ajax', [], false))
        ->toThrow(RuntimeException::class, 'Q81888 is a club, not a stadium');
    expect(Entity::query()->count())->toBe(1);
});

it('syncCatalogue creates the missing child row of a stored entity with the child columns', function () {
    // An entity written without its child row (by hand, or before EntityWriter existed).
    $id = DB::table('entities')->insertGetId(['kind' => EntityKind::Club->value, 'name' => 'AFC Ajax', 'wikidata_qid' => 'Q81888', 'created_at' => now(), 'updated_at' => now()]);

    $synced = app(EntityWriter::class)->syncCatalogue(EntityKind::Club, 'Q81888', 'AFC Ajax', ['city' => 'Amsterdam', 'founded_year' => 1900], false);

    expect($synced->id)->toBe($id)
        ->and(Club::query()->findOrFail($id)->only(['city', 'founded_year']))->toBe(['city' => 'Amsterdam', 'founded_year' => 1900]);
});

it('syncCatalogue refuses a name whose norm() is empty and writes nothing', function () {
    $entity = app(EntityWriter::class)->syncCatalogue(EntityKind::Club, 'Q81888', 'AFC Ajax', [], false);

    expect(fn () => app(EntityWriter::class)->syncCatalogue(EntityKind::Club, 'Q81888', '!!!', [], false))
        ->toThrow(InvalidArgumentException::class, 'Q81888: the name "!!!" has no letter or digit left after TextNormalizer::norm()');
    expect(fn () => app(EntityWriter::class)->syncCatalogue(EntityKind::Club, 'Q81889', '—', [], false))
        ->toThrow(InvalidArgumentException::class, 'Q81889: the name "—" has no letter or digit left after TextNormalizer::norm()');

    expect($entity->fresh()?->name)->toBe('AFC Ajax')
        ->and(syncedAliases($entity))->toBe([['AFC Ajax', 'name']])
        ->and(Entity::query()->count())->toBe(1);
});

it('syncCatalogue refuses a name whose norm() is longer than entity_aliases.alias_norm before any write', function () {
    $entity = app(EntityWriter::class)->syncCatalogue(EntityKind::Club, 'Q81888', 'AFC Ajax', [], false);
    // 76 characters, 152 after norm() (ß becomes ss).
    $long = str_repeat('ß', 76);
    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    expect(fn () => app(EntityWriter::class)->syncCatalogue(EntityKind::Club, 'Q81888', $long, [], false))
        ->toThrow(InvalidArgumentException::class, "Q81888: the name \"$long\" is 152 characters long after TextNormalizer::norm(), more than 150");
    expect(fn () => app(EntityWriter::class)->syncCatalogue(EntityKind::Club, 'Q81889', $long, ['city' => 'Amsterdam'], true))
        ->toThrow(InvalidArgumentException::class, "Q81889: the name \"$long\" is 152 characters long after TextNormalizer::norm(), more than 150");

    expect($writes)->toBe([])
        ->and($entity->fresh()?->name)->toBe('AFC Ajax')
        ->and(syncedAliases($entity))->toBe([['AFC Ajax', 'name']])
        ->and(Entity::query()->count())->toBe(1);
});

it('syncCatalogue takes a name whose norm() is exactly as long as entity_aliases.alias_norm', function () {
    $entity = app(EntityWriter::class)->syncCatalogue(EntityKind::Club, 'Q81888', str_repeat('ß', 75), [], false);

    expect($entity->aliases()->sole()->alias_norm)->toBe(str_repeat('ss', 75));
});

it('syncCatalogue never adopts a row without a QID by its name', function () {
    $prototype = app(EntityWriter::class)->create(EntityKind::Person, 'Luka Modrić');

    $synced = app(EntityWriter::class)->syncCatalogue(EntityKind::Person, 'Q483837', 'Luka Modrić', [], false);

    expect($synced->id)->not->toBe($prototype->id)
        ->and($prototype->fresh()?->wikidata_qid)->toBeNull()
        ->and(Entity::query()->where('name', 'Luka Modrić')->count())->toBe(2);
});

it('replaceSpells keeps matching player spells, deletes the rest, adds the missing ones and leaves coach spells', function () {
    $writer = app(EntityWriter::class);
    $person = $writer->syncCatalogue(EntityKind::Person, 'Q615', 'Lionel Messi', [], false);
    $barca = $writer->syncCatalogue(EntityKind::Club, 'Q7156', 'FC Barcelona', [], false);
    $psg = $writer->syncCatalogue(EntityKind::Club, 'Q483020', 'Paris Saint-Germain F.C.', [], false);
    $barcaSpell = ['team_id' => $barca->id, 'team_kind' => EntityKind::Club, 'started_on' => '2004-10-16', 'ended_on' => '2021-08-05', 'started_year' => 2004, 'ended_year' => 2021, 'is_loan' => false];
    $loan = ['team_id' => $psg->id, 'team_kind' => EntityKind::Club, 'started_on' => null, 'ended_on' => null, 'started_year' => 2021, 'ended_year' => null, 'is_loan' => true];
    $coach = Spell::query()->create(['person_id' => $person->id, 'team_id' => $barca->id, 'team_kind' => EntityKind::Club, 'role' => SpellRole::Coach, 'started_year' => 2030]);

    expect($writer->replaceSpells($person->id, [$barcaSpell, $loan, $loan]))->toBe(['created' => 3, 'deleted' => 0]);
    $kept = Spell::query()->where('person_id', $person->id)->where('team_id', $barca->id)->where('role', SpellRole::Player)->value('id');

    expect($writer->replaceSpells($person->id, [$barcaSpell, $loan]))->toBe(['created' => 0, 'deleted' => 1])
        ->and($writer->replaceSpells($person->id, [$barcaSpell, [...$loan, 'is_loan' => false]]))->toBe(['created' => 1, 'deleted' => 1])
        ->and($writer->replaceSpells($person->id, [$barcaSpell, [...$loan, 'is_loan' => false]]))->toBe(['created' => 0, 'deleted' => 0]);

    $spells = Spell::query()->where('person_id', $person->id)->where('role', SpellRole::Player)->orderBy('id')->get();
    expect($spells)->toHaveCount(2)
        ->and($spells[0]->id)->toBe($kept)
        ->and($spells[1]->only(['team_id', 'team_kind', 'started_on', 'ended_on', 'started_year', 'ended_year', 'is_loan', 'fee_eur']))
        ->toBe(['team_id' => $psg->id, 'team_kind' => EntityKind::Club, 'started_on' => null, 'ended_on' => null, 'started_year' => 2021, 'ended_year' => null, 'is_loan' => false, 'fee_eur' => null])
        ->and($coach->fresh())->not->toBeNull();

    expect($writer->replaceSpells($person->id, []))->toBe(['created' => 0, 'deleted' => 2])
        ->and(Spell::query()->where('person_id', $person->id)->pluck('id')->all())->toBe([$coach->id]);
});

it('replaceSpells stores a national team spell with its team kind and writes nothing the second time', function () {
    $writer = app(EntityWriter::class);
    $person = $writer->syncCatalogue(EntityKind::Person, 'Q615', 'Lionel Messi', [], false);
    $barca = $writer->syncCatalogue(EntityKind::Club, 'Q7156', 'FC Barcelona', [], false);
    $argentina = $writer->create(EntityKind::NationalTeam, 'Argentina national football team', ['gender' => TeamGender::Men]);
    $rows = [
        ['team_id' => $barca->id, 'team_kind' => EntityKind::Club, 'started_on' => '2004-10-16', 'ended_on' => '2021-08-05', 'started_year' => 2004, 'ended_year' => 2021, 'is_loan' => false],
        ['team_id' => $argentina->id, 'team_kind' => EntityKind::NationalTeam, 'started_on' => null, 'ended_on' => null, 'started_year' => 2005, 'ended_year' => null, 'is_loan' => false],
    ];

    expect($writer->replaceSpells($person->id, $rows))->toBe(['created' => 2, 'deleted' => 0])
        ->and(DB::table('spells')->where('person_id', $person->id)->orderBy('team_kind')->pluck('team_kind', 'team_id')->all())
        ->toBe([$barca->id => 'club', $argentina->id => 'national_team']);

    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });
    expect($writer->replaceSpells($person->id, $rows))->toBe(['created' => 0, 'deleted' => 0])
        ->and($writes)->toBe([]);
});

it('replaceClubStadiums diffs the rows on stadium and years', function () {
    $writer = app(EntityWriter::class);
    $club = $writer->syncCatalogue(EntityKind::Club, 'Q9617', 'Arsenal F.C.', [], false);
    $highbury = $writer->syncCatalogue(EntityKind::Stadium, 'Q990102', 'Highbury', [], false);
    $emirates = $writer->syncCatalogue(EntityKind::Stadium, 'Q163995', 'Emirates Stadium', [], false);
    $old = ['stadium_id' => $highbury->id, 'from_year' => 1913, 'to_year' => 2006];
    $new = ['stadium_id' => $emirates->id, 'from_year' => 2006, 'to_year' => null];

    expect($writer->replaceClubStadiums($club->id, [$old, $new]))->toBe(['created' => 2, 'deleted' => 0])
        ->and($writer->replaceClubStadiums($club->id, [$old, $new]))->toBe(['created' => 0, 'deleted' => 0])
        ->and($writer->replaceClubStadiums($club->id, [[...$old, 'from_year' => null], $new]))->toBe(['created' => 1, 'deleted' => 1])
        ->and(ClubStadium::query()->where('club_id', $club->id)->orderBy('stadium_id')->get()
            ->map(fn (ClubStadium $cs) => [$cs->stadium_id, $cs->from_year, $cs->to_year])->all())
        ->toBe([[$highbury->id, null, 2006], [$emirates->id, 2006, null]]);
});
