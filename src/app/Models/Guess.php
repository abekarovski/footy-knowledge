<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One answer given in a round. target is word (Longest Word), pair:<i> (Connections), q:<n> (Quickfire),
 * step:<n> (Step by Step), or A to D / F (Associations columns and final).
 *
 * @property int $id
 * @property int $play_round_id
 * @property string $target
 * @property string $input
 * @property string $input_norm
 * @property bool $accepted
 * @property int $points
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['play_round_id', 'target', 'input', 'input_norm', 'accepted', 'points'])]
class Guess extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return BelongsTo<PlayRound, $this>
     */
    public function playRound(): BelongsTo
    {
        return $this->belongsTo(PlayRound::class);
    }

    protected function casts(): array
    {
        return [
            'accepted' => 'boolean',
            'points' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}
