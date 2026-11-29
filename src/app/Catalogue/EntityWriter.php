<?php

namespace App\Catalogue;

use App\Enums\AliasType;
use App\Enums\EntityKind;
use App\Enums\SpellRole;
use App\Models\Club;
use App\Models\ClubStadium;
use App\Models\Competition;
use App\Models\Edition;
use App\Models\Entity;
use App\Models\EntityAlias;
use App\Models\Nation;
use App\Models\NationalTeam;
use App\Models\Person;
use App\Models\Spell;
use App\Models\Stadium;
use App\Support\TextNormalizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The only way catalogue entities are written: the entities row, its child row and its name alias go in
 * together, so no entity exists without its child row and its canonical name in entity_aliases.
 *
 * Aliases are strings (type nickname) or ['alias' => string, 'type' => AliasType]. An alias whose norm() is
 * already one of the entity's aliases is skipped. A name or alias longer than CatalogueSnapshot::NAME_NORM_MAX after
 * TextNormalizer::norm() (the length of entity_aliases.alias_norm) is refused before any write.
 *
 * Entities are never deleted here. Spells and club_stadiums rows are child data of the Wikidata catalogue:
 * replaceSpells() and replaceClubStadiums() may delete and recreate them. A spell's team is a club or a national
 * team (team_id, team_kind).
 *
 * @phpstan-type SpellRow array{team_id: int, team_kind: EntityKind, started_on: ?string, ended_on: ?string, started_year: ?int, ended_year: ?int, is_loan: bool}
 * @phpstan-type ClubStadiumRow array{stadium_id: int, from_year: ?int, to_year: ?int}
 */
class EntityWriter
{
    /**
     * What replaceSpells() compares two spells on.
     *
     * @param  SpellRow  $row
     */
    public static function spellKey(array $row): string
    {
        return implode('|', [
            $row['team_id'], $row['team_kind']->value, $row['started_on'] ?? '-', $row['ended_on'] ?? '-', $row['started_year'] ?? '-', $row['ended_year'] ?? '-',
            $row['is_loan'] ? 1 : 0,
        ]);
    }

    /**
     * A stored player spell as a replaceSpells() row.
     *
     * @return SpellRow
     */
    public static function spellRow(Spell $spell): array
    {
        return [
            'team_id' => $spell->team_id,
            'team_kind' => $spell->team_kind,
            'started_on' => $spell->started_on?->format('Y-m-d'),
            'ended_on' => $spell->ended_on?->format('Y-m-d'),
            'started_year' => $spell->started_year,
            'ended_year' => $spell->ended_year,
            'is_loan' => $spell->is_loan,
        ];
    }

    /**
     * What replaceClubStadiums() compares two rows on.
     *
     * @param  ClubStadiumRow  $row
     */
    public static function clubStadiumKey(array $row): string
    {
        return implode('|', [$row['stadium_id'], $row['from_year'] ?? '-', $row['to_year'] ?? '-']);
    }

    /**
     * A stored club_stadiums row as a replaceClubStadiums() row.
     *
     * @return ClubStadiumRow
     */
    public static function clubStadiumRow(ClubStadium $row): array
    {
        return ['stadium_id' => $row->stadium_id, 'from_year' => $row->from_year, 'to_year' => $row->to_year];
    }

    /**
     * @param  array<string, mixed>  $attributes  child-table columns
     * @param  list<string|array{alias: string, type: AliasType}>  $aliases
     *
     * @throws InvalidArgumentException when the name or an alias is too long after TextNormalizer::norm()
     */
    public function create(EntityKind $kind, string $name, array $attributes = [], array $aliases = []): Entity
    {
        self::assertNormFits($name, $aliases);

        return $this->insert($kind, $name, $attributes, $aliases);
    }

    /**
     * The entity with this kind and name, created when missing. An existing one gets the given child columns
     * and any aliases it doesn't have yet.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string|array{alias: string, type: AliasType}>  $aliases
     *
     * @throws InvalidArgumentException when the name or an alias is too long after TextNormalizer::norm()
     */
    public function findOrCreate(EntityKind $kind, string $name, array $attributes = [], array $aliases = []): Entity
    {
        self::assertNormFits($name, $aliases);

        return DB::transaction(function () use ($kind, $name, $attributes, $aliases) {
            $entity = Entity::query()->where('kind', $kind)->where('name', $name)->lockForUpdate()->first();
            if ($entity === null) {
                return $this->create($kind, $name, $attributes, $aliases);
            }

            $child = $this->childClass($kind)::query()->findOrFail($entity->id);
            $child->fill($attributes);
            if ($child->isDirty()) {
                $child->save();
            }
            $this->addAliases($entity, $aliases);

            return $entity;
        });
    }

    /**
     * The entity with this Wikidata QID, brought in line with the content pack: found by its QID first, else a
     * row of the same kind and name without a QID is adopted, else it is created. A new name renames the entity
     * and its one name alias. Aliases not given any more are deleted (never the name alias), missing ones are
     * added, and one whose norm() is already there takes the given spelling and type. Given child columns are
     * written to the child row (created when missing) when they differ; without any the child row is not touched.
     * An entity already in line is not written.
     *
     * @param  list<string|array{alias: string, type: AliasType}>  $aliases  without the name alias
     * @param  array<string, mixed>  $attributes  child-table columns the pack sets (a competition's type)
     *
     * @throws InvalidArgumentException when the name or an alias is too long after TextNormalizer::norm()
     * @throws RuntimeException when the QID belongs to an entity of another kind
     */
    public function syncByQid(EntityKind $kind, string $qid, string $name, array $aliases, array $attributes = []): Entity
    {
        self::assertNormFits($name, $aliases, $qid);

        return DB::transaction(function () use ($kind, $qid, $name, $aliases, $attributes) {
            $entity = Entity::query()->where('wikidata_qid', $qid)->lockForUpdate()->first();
            if ($entity !== null && $entity->kind !== $kind) {
                throw new RuntimeException("$qid is a {$entity->kind->value}, not a {$kind->value}.");
            }
            $entity ??= Entity::query()->where('kind', $kind)->where('name', $name)->whereNull('wikidata_qid')
                ->orderBy('id')->lockForUpdate()->first();
            if ($entity === null) {
                return $this->insert($kind, $name, $attributes, $aliases, $qid);
            }

            $entity->fill(['wikidata_qid' => $qid, 'name' => $name]);
            if ($entity->isDirty()) {
                $entity->save();
            }
            if ($attributes !== []) {
                $this->syncChild($kind, $entity, $attributes);
            }
            $this->syncAliases($entity, $name, $aliases);

            return $entity;
        });
    }

    /**
     * The entity with this Wikidata QID, brought in line with the catalogue snapshot (catalogue:sync): found by its
     * QID only (a row without a QID is never adopted by its name), else created with the QID, the child columns and
     * only its name alias. An existing one gets the given child columns (its child row is created when missing);
     * with $keepName false a new name renames
     * the entity and its name alias (another alias with the new name's norm() is deleted first). With $keepName
     * true (an entity of the content pack, which owns names and aliases) the name and aliases are never touched.
     * Other aliases are never touched either. An entity already in line is not written.
     *
     * @param  array<string, mixed>  $attributes  child-table columns
     *
     * @throws InvalidArgumentException when the name has no letter or digit left after TextNormalizer::norm(), or
     *                                  more than CatalogueSnapshot::NAME_NORM_MAX
     * @throws RuntimeException when the QID belongs to an entity of another kind
     */
    public function syncCatalogue(EntityKind $kind, string $qid, string $name, array $attributes, bool $keepName): Entity
    {
        // The name alias needs an alias_norm of 1 to NAME_NORM_MAX characters; CatalogueSnapshot refuses such a
        // name first. Checked before any write: strict MySQL would only reject the alias write ("Data too long").
        if (TextNormalizer::norm($name) === '') {
            throw new InvalidArgumentException("$qid: the name \"$name\" has no letter or digit left after TextNormalizer::norm().");
        }
        self::assertNormFits($name, [], $qid);

        return DB::transaction(function () use ($kind, $qid, $name, $attributes, $keepName) {
            $entity = Entity::query()->where('wikidata_qid', $qid)->lockForUpdate()->first();
            if ($entity === null) {
                return $this->insert($kind, $name, $attributes, [], $qid);
            }
            if ($entity->kind !== $kind) {
                throw new RuntimeException("$qid is a {$entity->kind->value}, not a {$kind->value}.");
            }

            $this->syncChild($kind, $entity, $attributes);
            if (! $keepName && $entity->name !== $name) {
                $this->rename($entity, $name);
            }

            return $entity;
        });
    }

    /**
     * Makes the person's player spells exactly $rows, compared as a multiset on spellKey(): matching rows stay,
     * the others are deleted, the missing ones inserted (fee_eur never set). Coach spells are never touched.
     *
     * @param  list<SpellRow>  $rows
     * @return array{created: int, deleted: int}
     */
    public function replaceSpells(int $personId, array $rows): array
    {
        return DB::transaction(function () use ($personId, $rows) {
            $stored = [];
            $spells = Spell::query()->where('person_id', $personId)->where('role', SpellRole::Player)->orderBy('id')->lockForUpdate()->get();
            foreach ($spells as $spell) {
                $stored[self::spellKey(self::spellRow($spell))][] = $spell->id;
            }

            $missing = [];
            foreach ($rows as $row) {
                $key = self::spellKey($row);
                if (($stored[$key] ?? []) !== []) {
                    array_shift($stored[$key]);
                } else {
                    $missing[] = $row;
                }
            }

            $deleted = array_merge([], ...array_values($stored));
            if ($deleted !== []) {
                Spell::query()->whereKey($deleted)->delete();
            }
            if ($missing !== []) {
                $now = now();
                Spell::query()->insert(array_map(fn (array $row) => [
                    'person_id' => $personId,
                    'team_id' => $row['team_id'],
                    'team_kind' => $row['team_kind']->value,
                    'role' => SpellRole::Player->value,
                    'started_on' => $row['started_on'],
                    'ended_on' => $row['ended_on'],
                    'started_year' => $row['started_year'],
                    'ended_year' => $row['ended_year'],
                    'is_loan' => $row['is_loan'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $missing));
            }

            return ['created' => count($missing), 'deleted' => count($deleted)];
        });
    }

    /**
     * Makes the club's home stadium rows exactly $rows, compared as a multiset on (stadium_id, from_year, to_year)
     * like replaceSpells().
     *
     * @param  list<ClubStadiumRow>  $rows
     * @return array{created: int, deleted: int}
     */
    public function replaceClubStadiums(int $clubId, array $rows): array
    {
        return DB::transaction(function () use ($clubId, $rows) {
            $stored = [];
            foreach (ClubStadium::query()->where('club_id', $clubId)->orderBy('id')->lockForUpdate()->get() as $row) {
                $stored[self::clubStadiumKey(self::clubStadiumRow($row))][] = $row->id;
            }

            $missing = [];
            foreach ($rows as $row) {
                $key = self::clubStadiumKey($row);
                if (($stored[$key] ?? []) !== []) {
                    array_shift($stored[$key]);
                } else {
                    $missing[] = $row;
                }
            }

            $deleted = array_merge([], ...array_values($stored));
            if ($deleted !== []) {
                ClubStadium::query()->whereKey($deleted)->delete();
            }
            if ($missing !== []) {
                $now = now();
                ClubStadium::query()->insert(array_map(fn (array $row) => [
                    'club_id' => $clubId,
                    'stadium_id' => $row['stadium_id'],
                    'from_year' => $row['from_year'],
                    'to_year' => $row['to_year'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $missing));
            }

            return ['created' => count($missing), 'deleted' => count($deleted)];
        });
    }

    /** Clears the nation's fifa_code (unique), so catalogue:sync can give the code to another nation. */
    public function clearFifaCode(int $nationId): void
    {
        Nation::query()->whereKey($nationId)->update(['fifa_code' => null]);
    }

    /**
     * Refuses a name or alias whose TextNormalizer::norm() is longer than CatalogueSnapshot::NAME_NORM_MAX, the
     * length of entity_aliases.alias_norm: norm() can lengthen a text (ß to ss, æ to ae, љ to lj), and strict MySQL
     * would only reject the alias write ("Data too long"). Called before any write.
     *
     * @param  list<string|array{alias: string, type: AliasType}>  $aliases
     *
     * @throws InvalidArgumentException
     */
    private static function assertNormFits(string $name, array $aliases, ?string $qid = null): void
    {
        $prefix = $qid === null ? '' : "$qid: ";
        $texts = ["the name \"$name\"" => $name];
        foreach ($aliases as $alias) {
            $text = is_string($alias) ? $alias : $alias['alias'];
            $texts["the alias \"$text\" of \"$name\""] = $text;
        }
        foreach ($texts as $what => $text) {
            $length = mb_strlen(TextNormalizer::norm($text));
            if ($length > CatalogueSnapshot::NAME_NORM_MAX) {
                throw new InvalidArgumentException("$prefix$what is $length characters long after TextNormalizer::norm(), more than ".CatalogueSnapshot::NAME_NORM_MAX.' (entity_aliases.alias_norm).');
            }
        }
    }

    /**
     * Renames the entity and its name alias; another alias with the new name's norm() is deleted first, so
     * (entity_id, alias_norm) stays unique. The caller has checked that norm() is not empty.
     */
    private function rename(Entity $entity, string $name): void
    {
        $entity->update(['name' => $name]);

        $norm = TextNormalizer::norm($name);
        $nameAlias = null;
        foreach ($entity->aliases()->orderBy('id')->lockForUpdate()->get() as $row) {
            if ($row->type === AliasType::Name && $nameAlias === null) {
                $nameAlias = $row;
            } elseif ($row->alias_norm === $norm) {
                $row->delete();
            }
        }

        if ($nameAlias === null) {
            EntityAlias::query()->create(['entity_id' => $entity->id, 'alias' => $name, 'alias_norm' => $norm, 'type' => AliasType::Name]);
        } else {
            $nameAlias->update(['alias' => $name, 'alias_norm' => $norm]);
        }
    }

    /**
     * Gives the entity's child row the columns in $attributes, creating the row when it is missing; an unchanged
     * row is not written.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function syncChild(EntityKind $kind, Entity $entity, array $attributes): void
    {
        $child = $this->childClass($kind)::query()->lockForUpdate()->find($entity->id);
        if ($child === null) {
            $this->childClass($kind)::query()->create(['entity_id' => $entity->id, ...$attributes]);
        } else {
            $child->fill($attributes);
            if ($child->isDirty()) {
                $child->save();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string|array{alias: string, type: AliasType}>  $aliases
     */
    private function insert(EntityKind $kind, string $name, array $attributes, array $aliases, ?string $qid = null): Entity
    {
        return DB::transaction(function () use ($kind, $name, $attributes, $aliases, $qid) {
            $entity = Entity::query()->create(['kind' => $kind, 'name' => $name, 'wikidata_qid' => $qid]);
            $this->childClass($kind)::query()->create(['entity_id' => $entity->id, ...$attributes]);
            $this->addAliases($entity, [['alias' => $name, 'type' => AliasType::Name], ...$aliases], []);

            return $entity;
        });
    }

    /**
     * Makes the entity's aliases exactly its name alias plus $aliases (see syncByQid()).
     *
     * @param  list<string|array{alias: string, type: AliasType}>  $aliases
     */
    private function syncAliases(Entity $entity, string $name, array $aliases): void
    {
        $nameNorm = TextNormalizer::norm($name);
        $wanted = [];
        foreach ($aliases as $alias) {
            $alias = is_string($alias) ? ['alias' => $alias, 'type' => AliasType::Nickname] : $alias;
            $norm = TextNormalizer::norm($alias['alias']);
            if ($norm !== '' && $norm !== $nameNorm) {
                $wanted[$norm] ??= $alias;
            }
        }

        $nameAlias = null;
        foreach ($entity->aliases()->orderBy('id')->lockForUpdate()->get() as $row) {
            if ($row->type === AliasType::Name && $nameAlias === null) {
                $nameAlias = $row;

                continue;
            }
            // A second name alias, the new name as another type (it becomes the name alias), or one not given.
            if ($row->type === AliasType::Name || $row->alias_norm === $nameNorm || ! isset($wanted[$row->alias_norm])) {
                $row->delete();

                continue;
            }
            $row->fill($wanted[$row->alias_norm]);
            if ($row->isDirty()) {
                $row->save();
            }
            unset($wanted[$row->alias_norm]);
        }

        if ($nameAlias === null) {
            EntityAlias::query()->create(['entity_id' => $entity->id, 'alias' => $name, 'alias_norm' => $nameNorm, 'type' => AliasType::Name]);
        } else {
            $nameAlias->fill(['alias' => $name, 'alias_norm' => $nameNorm]);
            if ($nameAlias->isDirty()) {
                $nameAlias->save();
            }
        }

        $this->addAliases($entity, array_values($wanted));
    }

    /**
     * @param  list<string|array{alias: string, type: AliasType}>  $aliases
     * @param  list<string>|null  $known  the entity's alias norms when the caller knows them (a new entity: none)
     */
    private function addAliases(Entity $entity, array $aliases, ?array $known = null): void
    {
        $known ??= $entity->aliases()->pluck('alias_norm')->all();
        foreach ($aliases as $alias) {
            ['alias' => $text, 'type' => $type] = is_string($alias) ? ['alias' => $alias, 'type' => AliasType::Nickname] : $alias;
            $norm = TextNormalizer::norm($text);
            if ($norm === '' || in_array($norm, $known, true)) {
                continue;
            }
            EntityAlias::query()->create(['entity_id' => $entity->id, 'alias' => $text, 'alias_norm' => $norm, 'type' => $type]);
            $known[] = $norm;
        }
    }

    /**
     * @return class-string<Model>
     */
    private function childClass(EntityKind $kind): string
    {
        return match ($kind) {
            EntityKind::Person => Person::class,
            EntityKind::Club => Club::class,
            EntityKind::Nation => Nation::class,
            EntityKind::Stadium => Stadium::class,
            EntityKind::Competition => Competition::class,
            EntityKind::Edition => Edition::class,
            EntityKind::NationalTeam => NationalTeam::class,
        };
    }
}
