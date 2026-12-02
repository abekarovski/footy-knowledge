<?php

namespace App\Models;

use App\Enums\Confirmation;
use App\Enums\EntityKind;
use App\Enums\FactSource;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person in a team's squad for an edition. The team (team_id, team_kind) is one of the edition's teams.
 *
 * @property int $id
 * @property int $edition_id
 * @property int $team_id
 * @property EntityKind $team_kind
 * @property int $person_id
 * @property int|null $shirt_number
 * @property FactSource|null $source
 * @property string|null $source_ref
 * @property CarbonImmutable|null $retrieved_at
 * @property FactSource|null $second_source
 * @property string|null $second_source_ref
 * @property CarbonImmutable|null $second_retrieved_at
 * @property Confirmation|null $confirmation
 */
#[Fillable([
    'edition_id', 'team_id', 'team_kind', 'person_id', 'shirt_number',
    'source', 'source_ref', 'retrieved_at', 'second_source', 'second_source_ref', 'second_retrieved_at', 'confirmation',
])]
class Squad extends Model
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
    public function team(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'team_id');
    }

    /**
     * @return BelongsTo<Person, $this>
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id', 'entity_id');
    }

    protected function casts(): array
    {
        return [
            'team_kind' => EntityKind::class,
            'shirt_number' => 'integer',
            'source' => FactSource::class,
            'retrieved_at' => 'immutable_date',
            'second_source' => FactSource::class,
            'second_retrieved_at' => 'immutable_date',
            'confirmation' => Confirmation::class,
        ];
    }
}
