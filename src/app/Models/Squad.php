<?php

namespace App\Models;

use App\Enums\EntityKind;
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
 */
#[Fillable(['edition_id', 'team_id', 'team_kind', 'person_id', 'shirt_number'])]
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
        ];
    }
}
