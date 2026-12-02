<?php

namespace App\Models;

use App\Enums\Confirmation;
use App\Enums\EntityKind;
use App\Enums\FactSource;
use App\Enums\Stage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A team of an edition (a club or a national team, through team_id and team_kind) with its final position (1 is the
 * winner), the stage it reached and its record.
 *
 * @property int $id
 * @property int $edition_id
 * @property int $team_id
 * @property EntityKind $team_kind
 * @property int|null $position
 * @property Stage|null $stage
 * @property int|null $played
 * @property int|null $won
 * @property int|null $drawn
 * @property int|null $lost
 * @property int|null $goals_for
 * @property int|null $goals_against
 * @property int|null $points
 * @property FactSource|null $source
 * @property string|null $source_ref
 * @property CarbonImmutable|null $retrieved_at
 * @property FactSource|null $second_source
 * @property string|null $second_source_ref
 * @property CarbonImmutable|null $second_retrieved_at
 * @property Confirmation|null $confirmation
 */
#[Fillable([
    'edition_id', 'team_id', 'team_kind', 'position', 'stage', 'played', 'won', 'drawn', 'lost', 'goals_for',
    'goals_against', 'points',
    'source', 'source_ref', 'retrieved_at', 'second_source', 'second_source_ref', 'second_retrieved_at', 'confirmation',
])]
class EditionTeam extends Model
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

    protected function casts(): array
    {
        return [
            'team_kind' => EntityKind::class,
            'stage' => Stage::class,
            'position' => 'integer',
            'played' => 'integer',
            'won' => 'integer',
            'drawn' => 'integer',
            'lost' => 'integer',
            'goals_for' => 'integer',
            'goals_against' => 'integer',
            'points' => 'integer',
            'source' => FactSource::class,
            'retrieved_at' => 'immutable_date',
            'second_source' => FactSource::class,
            'second_retrieved_at' => 'immutable_date',
            'confirmation' => Confirmation::class,
        ];
    }
}
