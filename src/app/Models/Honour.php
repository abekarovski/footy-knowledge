<?php

namespace App\Models;

use App\Enums\Confirmation;
use App\Enums\FactSource;
use Carbon\CarbonImmutable;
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
 * @property FactSource|null $source
 * @property string|null $source_ref
 * @property CarbonImmutable|null $retrieved_at
 * @property FactSource|null $second_source
 * @property string|null $second_source_ref
 * @property CarbonImmutable|null $second_retrieved_at
 * @property Confirmation|null $confirmation
 */
#[Fillable([
    'edition_id', 'winner_id',
    'source', 'source_ref', 'retrieved_at', 'second_source', 'second_source_ref', 'second_retrieved_at', 'confirmation',
])]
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

    protected function casts(): array
    {
        return [
            'source' => FactSource::class,
            'retrieved_at' => 'immutable_date',
            'second_source' => FactSource::class,
            'second_retrieved_at' => 'immutable_date',
            'confirmation' => Confirmation::class,
        ];
    }
}
