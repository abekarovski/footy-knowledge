<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A puzzle used by a round (Quickfire has 10, positions 1 to 10). Once a puzzle has one, its content and solution
 * are frozen.
 *
 * @property int $id
 * @property int $round_id
 * @property int $puzzle_id
 * @property int $position
 */
#[Fillable(['round_id', 'puzzle_id', 'position'])]
class RoundPuzzle extends Model
{
    public $timestamps = false;

    /**
     * @return BelongsTo<Round, $this>
     */
    public function round(): BelongsTo
    {
        return $this->belongsTo(Round::class);
    }

    /**
     * @return BelongsTo<Puzzle, $this>
     */
    public function puzzle(): BelongsTo
    {
        return $this->belongsTo(Puzzle::class);
    }
}
