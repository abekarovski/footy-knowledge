<?php

namespace App\Models;

use App\Enums\Confirmation;
use App\Enums\DatePrecision;
use App\Enums\EntityKind;
use App\Enums\FactSource;
use App\Enums\SpellRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person at a team as player or coach: a club, or a national team (a national team career). The team is
 * (team_id, team_kind), and the database refuses any other kind. A transfer is the start of a spell; the previous
 * spell is the club left.
 * started_on/ended_on are set only when the day is known, started_year/ended_year whenever the year is, and the
 * *_precision says how much the source knew. league_apps and league_goals are Wikidata's P1350 and P1351: on a club
 * spell league only, on a national team spell caps and international goals.
 *
 * @property int $id
 * @property int $person_id
 * @property int $team_id
 * @property EntityKind $team_kind
 * @property SpellRole $role
 * @property CarbonImmutable|null $started_on
 * @property CarbonImmutable|null $ended_on
 * @property int|null $started_year
 * @property int|null $ended_year
 * @property int|null $started_month
 * @property DatePrecision|null $started_precision
 * @property int|null $ended_month
 * @property DatePrecision|null $ended_precision
 * @property bool $is_loan
 * @property int|null $fee_eur
 * @property int|null $league_apps
 * @property int|null $league_goals
 * @property FactSource|null $source
 * @property string|null $source_ref
 * @property CarbonImmutable|null $retrieved_at
 * @property FactSource|null $second_source
 * @property string|null $second_source_ref
 * @property CarbonImmutable|null $second_retrieved_at
 * @property Confirmation|null $confirmation
 */
#[Fillable([
    'person_id', 'team_id', 'team_kind', 'role', 'started_on', 'ended_on', 'started_year', 'ended_year', 'is_loan', 'fee_eur',
    'started_month', 'started_precision', 'ended_month', 'ended_precision', 'league_apps', 'league_goals',
    'source', 'source_ref', 'retrieved_at', 'second_source', 'second_source_ref', 'second_retrieved_at', 'confirmation',
])]
class Spell extends Model
{
    /** Same as the column defaults, so a new model matches its row. */
    protected $attributes = ['is_loan' => false];

    /**
     * @return BelongsTo<Person, $this>
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id', 'entity_id');
    }

    /**
     * The club or national team entity.
     *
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
            'role' => SpellRole::class,
            'started_on' => 'immutable_date',
            'ended_on' => 'immutable_date',
            'started_year' => 'integer',
            'ended_year' => 'integer',
            'is_loan' => 'boolean',
            'fee_eur' => 'integer',
            'started_month' => 'integer',
            'started_precision' => DatePrecision::class,
            'ended_month' => 'integer',
            'ended_precision' => DatePrecision::class,
            'league_apps' => 'integer',
            'league_goals' => 'integer',
            'source' => FactSource::class,
            'retrieved_at' => 'immutable_date',
            'second_source' => FactSource::class,
            'second_retrieved_at' => 'immutable_date',
            'confirmation' => Confirmation::class,
        ];
    }
}
