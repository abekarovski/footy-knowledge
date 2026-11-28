<?php

namespace App\Models;

use App\Enums\AliasType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One accepted way to write an entity, shared by every game. alias_norm is TextNormalizer::norm($alias).
 *
 * @property int $id
 * @property int $entity_id
 * @property string $alias
 * @property string $alias_norm
 * @property AliasType $type
 */
#[Fillable(['entity_id', 'alias', 'alias_norm', 'type'])]
class EntityAlias extends Model
{
    /**
     * @return BelongsTo<Entity, $this>
     */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    protected function casts(): array
    {
        return [
            'type' => AliasType::class,
        ];
    }
}
