<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One user's play-through of a round set (at most one per user and set).
 *
 * @property int $id
 * @property int $user_id
 * @property int $round_set_id
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $finished_at
 * @property int $total_score
 */
#[Fillable(['user_id', 'round_set_id', 'started_at', 'finished_at', 'total_score'])]
class Play extends Model
{
    /** Same as the column defaults, so a new model matches its row. */
    protected $attributes = ['total_score' => 0];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<RoundSet, $this>
     */
    public function roundSet(): BelongsTo
    {
        return $this->belongsTo(RoundSet::class);
    }

    /**
     * @return HasMany<PlayRound, $this>
     */
    public function playRounds(): HasMany
    {
        return $this->hasMany(PlayRound::class);
    }

    public function isFinished(): bool
    {
        return $this->finished_at !== null;
    }

    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'total_score' => 'integer',
        ];
    }
}
