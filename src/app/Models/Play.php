<?php

namespace App\Models;

use App\Enums\Game;
use App\Enums\RoundSetKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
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
 * @property bool $ranked false for a guest's play, also once the guest signed up: it is on no leaderboard
 */
#[Fillable(['user_id', 'round_set_id', 'started_at', 'finished_at', 'total_score', 'ranked'])]
class Play extends Model
{
    /** Same as the column defaults, so a new model matches its row. */
    protected $attributes = ['total_score' => 0, 'ranked' => true];

    /**
     * The player, also when the account is deleted: a duel play stays with the anonymised account.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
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

    /** Finishes the play with the score its rounds have now. */
    public function markFinished(): void
    {
        $this->total_score = (int) $this->playRounds()->sum('score');
        $this->finished_at = now()->toImmutable();
        $this->save();
    }

    /**
     * Plays of the five-game match (solo round sets).
     *
     * @param  Builder<Play>  $query
     */
    #[Scope]
    protected function matches(Builder $query): void
    {
        $query->whereHas('roundSet', fn (Builder $q) => $q->where('kind', RoundSetKind::Solo));
    }

    /**
     * Single plays of one game (single round sets whose one round is that game).
     *
     * @param  Builder<Play>  $query
     */
    #[Scope]
    protected function singles(Builder $query, Game $game): void
    {
        $query->whereHas('roundSet', fn (Builder $q) => $q
            ->where('kind', RoundSetKind::Single)
            ->whereHas('rounds', fn (Builder $r) => $r->where('game', $game)));
    }

    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'total_score' => 'integer',
            'ranked' => 'boolean',
        ];
    }
}
