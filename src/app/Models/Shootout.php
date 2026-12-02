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
 * The penalty shootout that decided a match: its winner and, when the source says, the side that shot first. Both
 * are a club or a national team (team_id and team_kind pairs). Write shootouts through
 * App\Catalogue\EntityWriter::replaceShootouts().
 *
 * @property int $id
 * @property int $match_id
 * @property int $winner_team_id
 * @property EntityKind $winner_team_kind
 * @property int|null $first_shooter_team_id
 * @property EntityKind|null $first_shooter_team_kind
 * @property FactSource $source
 * @property string $source_ref
 * @property CarbonImmutable $retrieved_at
 * @property FactSource|null $second_source
 * @property string|null $second_source_ref
 * @property CarbonImmutable|null $second_retrieved_at
 * @property Confirmation $confirmation
 */
#[Fillable([
    'match_id', 'winner_team_id', 'winner_team_kind', 'first_shooter_team_id', 'first_shooter_team_kind', 'source',
    'source_ref', 'retrieved_at', 'second_source', 'second_source_ref', 'second_retrieved_at', 'confirmation',
])]
class Shootout extends Model
{
    /**
     * @return BelongsTo<FootballMatch, $this>
     */
    public function match(): BelongsTo
    {
        return $this->belongsTo(FootballMatch::class, 'match_id');
    }

    /**
     * @return BelongsTo<Entity, $this>
     */
    public function winner(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'winner_team_id');
    }

    /**
     * @return BelongsTo<Entity, $this>
     */
    public function firstShooter(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'first_shooter_team_id');
    }

    protected function casts(): array
    {
        return [
            'winner_team_kind' => EntityKind::class,
            'first_shooter_team_kind' => EntityKind::class,
            'source' => FactSource::class,
            'retrieved_at' => 'immutable_date',
            'second_source' => FactSource::class,
            'second_retrieved_at' => 'immutable_date',
            'confirmation' => Confirmation::class,
        ];
    }
}
