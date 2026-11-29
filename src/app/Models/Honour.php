<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An edition of a competition (its season: 2022 or 2022-23) won by any entity: a club, a nation or a person
 * (awards). Unique per edition and winner.
 *
 * @property int $id
 * @property int $edition_id
 * @property int $winner_id
 */
#[Fillable(['edition_id', 'winner_id'])]
class Honour extends Model
{
    /**
     * @return BelongsTo<Edition, $this>
     */
    public function edition(): BelongsTo
    {
        return $this->belongsTo(Edition::class, 'edition_id', 'entity_id');
    }

    /**
     * @return BelongsTo<Entity, $this>
     */
    public function winner(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'winner_id');
    }
}
