<?php

namespace App\Models;

use App\Enums\SpellRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person at a club as player or coach. A transfer is the start of a spell; the previous spell is the club left.
 *
 * @property int $id
 * @property int $person_id
 * @property int $club_id
 * @property SpellRole $role
 * @property CarbonImmutable|null $started_on
 * @property CarbonImmutable|null $ended_on
 * @property bool $is_loan
 * @property int|null $fee_eur
 */
#[Fillable(['person_id', 'club_id', 'role', 'started_on', 'ended_on', 'is_loan', 'fee_eur'])]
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
     * @return BelongsTo<Club, $this>
     */
    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class, 'club_id', 'entity_id');
    }

    protected function casts(): array
    {
        return [
            'role' => SpellRole::class,
            'started_on' => 'immutable_date',
            'ended_on' => 'immutable_date',
            'is_loan' => 'boolean',
            'fee_eur' => 'integer',
        ];
    }
}
