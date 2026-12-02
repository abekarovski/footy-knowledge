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
 * A goal of a match for a team (a club or a national team; an own goal sits on the benefiting team). The scorer is a
 * person only when the name resolved to one (person_id), else just scorer_name. minute is the base minute, stoppage
 * the part after "+". Write goals through App\Catalogue\EntityWriter::replaceGoals().
 *
 * @property int $id
 * @property int $match_id
 * @property int $team_id
 * @property EntityKind $team_kind
 * @property int|null $person_id
 * @property string $scorer_name
 * @property int|null $minute
 * @property int|null $stoppage
 * @property bool $penalty
 * @property bool $own_goal
 * @property FactSource $source
 * @property string $source_ref
 * @property CarbonImmutable $retrieved_at
 * @property FactSource|null $second_source
 * @property string|null $second_source_ref
 * @property CarbonImmutable|null $second_retrieved_at
 * @property Confirmation $confirmation
 */
#[Fillable([
    'match_id', 'team_id', 'team_kind', 'person_id', 'scorer_name', 'minute', 'stoppage', 'penalty', 'own_goal', 'source',
    'source_ref', 'retrieved_at', 'second_source', 'second_source_ref', 'second_retrieved_at', 'confirmation',
])]
class Goal extends Model
{
    /** Same as the column defaults, so a new model matches its row. */
    protected $attributes = ['penalty' => false, 'own_goal' => false];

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
            'minute' => 'integer',
            'stoppage' => 'integer',
            'penalty' => 'boolean',
            'own_goal' => 'boolean',
            'source' => FactSource::class,
            'retrieved_at' => 'immutable_date',
            'second_source' => FactSource::class,
            'second_retrieved_at' => 'immutable_date',
            'confirmation' => Confirmation::class,
        ];
    }
}
