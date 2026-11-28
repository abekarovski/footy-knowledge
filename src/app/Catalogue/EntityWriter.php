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
        return DB::transaction(function () use ($kind, $name, $attributes, $aliases) {
            $entity = Entity::query()->create(['kind' => $kind, 'name' => $name]);
            $this->childClass($kind)::query()->create(['entity_id' => $entity->id, ...$attributes]);
            $this->addAliases($entity, [['alias' => $name, 'type' => AliasType::Name], ...$aliases]);

            return $entity;
        });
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
