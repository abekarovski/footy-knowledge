<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A play's progress in one round. state holds what the prototype keeps per game in S (opened fields, current
 * step, links made).
 *
 * @property int $id
 * @property int $play_id
 * @property int $round_id
 * @property array<string, mixed>|null $state
 * @property int $score
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 */
#[Fillable(['play_id', 'round_id', 'state', 'score', 'started_at', 'finished_at'])]
class PlayRound extends Model
{
    /** Same as the column defaults, so a new model matches its row. */
    protected $attributes = ['score' => 0];

    /**
     * @return BelongsTo<Play, $this>
     */
    public function play(): BelongsTo
    {
        return $this->belongsTo(Play::class);
    }

    /**
     * @return BelongsTo<Round, $this>
     */
    public function round(): BelongsTo
    {
        return $this->belongsTo(Round::class);
    }

    /**
     * @return HasMany<Guess, $this>
     */
    public function guesses(): HasMany
    {
        return $this->hasMany(Guess::class);
    }

    protected function casts(): array
    {
        return [
            'state' => 'array',
            'score' => 'integer',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }
}
