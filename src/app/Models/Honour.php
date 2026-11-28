<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A competition won in a season (2022 or 2022-23) by any entity: a club, a nation or a person (awards).
 *
 * @property int $id
 * @property int $competition_id
 * @property int $winner_id
 * @property string $season
 */
#[Fillable(['competition_id', 'winner_id', 'season'])]
class Honour extends Model
{
    /**
     * @return BelongsTo<Competition, $this>
     */
    public function competition(): BelongsTo
    {
        return $this->belongsTo(Competition::class, 'competition_id', 'entity_id');
    }

    /**
     * @return BelongsTo<Entity, $this>
     */
    public function winner(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'winner_id');
    }
}
