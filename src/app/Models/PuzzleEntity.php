<?php

namespace App\Models;

use App\Enums\PuzzleEntityRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Link between a puzzle and an entity its solution, context or tags name. Rebuilt when the puzzle is created or its
 * solution, context or tags change; never written by hand.
 *
 * @property int $id
 * @property int $puzzle_id
 * @property int $entity_id
 * @property PuzzleEntityRole $role
 */
#[Fillable(['puzzle_id', 'entity_id', 'role'])]
class PuzzleEntity extends Model
{
    public $timestamps = false;

    /**
     * @return BelongsTo<Puzzle, $this>
     */
    public function puzzle(): BelongsTo
    {
        return $this->belongsTo(Puzzle::class);
    }

    /**
     * @return BelongsTo<Entity, $this>
     */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    protected function casts(): array
    {
        return [
            'role' => PuzzleEntityRole::class,
        ];
    }
}
