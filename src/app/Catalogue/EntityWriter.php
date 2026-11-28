<?php

namespace App\Catalogue;

use App\Enums\AliasType;
use App\Enums\EntityKind;
use App\Models\Club;
use App\Models\Competition;
use App\Models\Entity;
use App\Models\EntityAlias;
use App\Models\Nation;
use App\Models\Person;
use App\Models\Stadium;
use App\Support\TextNormalizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The only way catalogue entities are written: the entities row, its child row and its name alias go in
 * together, so no entity exists without its child row and its canonical name in entity_aliases.
 *
 * Aliases are strings (type nickname) or ['alias' => string, 'type' => AliasType]. An alias whose norm() is
 * already one of the entity's aliases is skipped.
 */
class EntityWriter
{
    /**
     * @param  array<string, mixed>  $attributes  child-table columns
     * @param  list<string|array{alias: string, type: AliasType}>  $aliases
     */
    public function create(EntityKind $kind, string $name, array $attributes = [], array $aliases = []): Entity
    {
        return $this->insert($kind, $name, $attributes, $aliases);
    }

    /**
     * The entity with this kind and name, created when missing. An existing one gets the given child columns
     * and any aliases it doesn't have yet.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string|array{alias: string, type: AliasType}>  $aliases
     */
    public function findOrCreate(EntityKind $kind, string $name, array $attributes = [], array $aliases = []): Entity
    {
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
     * added, and one whose norm() is already there takes the given spelling and type. An entity already in line
     * is not written.
     *
     * @param  list<string|array{alias: string, type: AliasType}>  $aliases  without the name alias
     *
     * @throws RuntimeException when the QID belongs to an entity of another kind
     */
    public function syncByQid(EntityKind $kind, string $qid, string $name, array $aliases): Entity
    {
        return DB::transaction(function () use ($kind, $qid, $name, $aliases) {
            $entity = Entity::query()->where('wikidata_qid', $qid)->lockForUpdate()->first();
            if ($entity !== null && $entity->kind !== $kind) {
                throw new RuntimeException("$qid is a {$entity->kind->value}, not a {$kind->value}.");
            }
            $entity ??= Entity::query()->where('kind', $kind)->where('name', $name)->whereNull('wikidata_qid')
                ->orderBy('id')->lockForUpdate()->first();
            if ($entity === null) {
                return $this->insert($kind, $name, [], $aliases, $qid);
            }

            $entity->fill(['wikidata_qid' => $qid, 'name' => $name]);
            if ($entity->isDirty()) {
                $entity->save();
            }
            $this->syncAliases($entity, $name, $aliases);

            return $entity;
        });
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
            $this->addAliases($entity, [['alias' => $name, 'type' => AliasType::Name], ...$aliases]);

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
     */
    private function addAliases(Entity $entity, array $aliases): void
    {
        $known = $entity->aliases()->pluck('alias_norm')->all();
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
        };
    }
}
