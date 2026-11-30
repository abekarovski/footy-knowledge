<?php

namespace App\Models;

use App\Enums\DuelStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A 1v1 duel: both players play the same round set. It outlives a deleted account: the player relations include
 * soft deleted users, who read as User::DELETED_NAME.
 *
 * @property int $id
 * @property int $round_set_id
 * @property int $challenger_id
 * @property int|null $opponent_id
 * @property DuelStatus $status
 * @property int|null $winner_id
 */
#[Fillable(['round_set_id', 'challenger_id', 'opponent_id', 'status', 'winner_id'])]
class Duel extends Model
{
    /**
     * @return BelongsTo<RoundSet, $this>
     */
    public function roundSet(): BelongsTo
    {
        return $this->belongsTo(RoundSet::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function challenger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'challenger_id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function opponent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opponent_id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function winner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'winner_id')->withTrashed();
    }

    protected function casts(): array
    {
        return [
            'status' => DuelStatus::class,
        ];
    }
}
