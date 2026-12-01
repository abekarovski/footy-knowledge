<?php

namespace App\Models;

use App\Enums\DuelEndReason;
use App\Enums\DuelStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A 1v1 duel: both players play the same round set. It exists once an invite is accepted. It outlives a deleted
 * account: the player relations include soft deleted users, who read as User::DELETED_NAME.
 *
 * Totals and per-round scores are not copied here: they are plays.total_score and play_rounds.score of the round
 * set. The `*_away_until` columns hold the end of a player's reconnect window while that player is away, the
 * `*_seen_at` columns the last heartbeat.
 *
 * @property int $id
 * @property int $round_set_id
 * @property int $challenger_id
 * @property int|null $opponent_id
 * @property DuelStatus $status
 * @property int|null $winner_id
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finish_deadline_at
 * @property CarbonImmutable|null $finished_at
 * @property DuelEndReason|null $end_reason
 * @property int|null $forfeited_by
 * @property CarbonImmutable|null $challenger_away_until
 * @property CarbonImmutable|null $opponent_away_until
 * @property CarbonImmutable|null $challenger_seen_at
 * @property CarbonImmutable|null $opponent_seen_at
 */
#[Fillable([
    'round_set_id', 'challenger_id', 'opponent_id', 'status', 'winner_id', 'started_at', 'finish_deadline_at',
    'finished_at', 'end_reason', 'forfeited_by', 'challenger_away_until', 'opponent_away_until',
    'challenger_seen_at', 'opponent_seen_at',
])]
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

    /**
     * @return BelongsTo<User, $this>
     */
    public function forfeitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'forfeited_by')->withTrashed();
    }

    /**
     * The invite that started it.
     *
     * @return HasOne<DuelInvite, $this>
     */
    public function invite(): HasOne
    {
        return $this->hasOne(DuelInvite::class);
    }

    /**
     * The two plays, one per player.
     *
     * @return HasMany<Play, $this>
     */
    public function plays(): HasMany
    {
        return $this->hasMany(Play::class, 'round_set_id', 'round_set_id');
    }

    public function isActive(): bool
    {
        return $this->status === DuelStatus::Active;
    }

    public function isPlayer(int $userId): bool
    {
        return $userId === $this->challenger_id || $userId === $this->opponent_id;
    }

    /** The other player's id. */
    public function otherPlayer(int $userId): int
    {
        return $userId === $this->challenger_id ? (int) $this->opponent_id : $this->challenger_id;
    }

    /** The column prefix of a player: `challenger` or `opponent`. */
    public function side(int $userId): string
    {
        return $userId === $this->challenger_id ? 'challenger' : 'opponent';
    }

    public function awayUntil(int $userId): ?CarbonImmutable
    {
        return $this->{$this->side($userId).'_away_until'};
    }

    public function seenAt(int $userId): ?CarbonImmutable
    {
        return $this->{$this->side($userId).'_seen_at'};
    }

    /**
     * @param  Builder<Duel>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('status', DuelStatus::Active);
    }

    /**
     * Duels the user plays in, as challenger or opponent.
     *
     * @param  Builder<Duel>  $query
     */
    #[Scope]
    protected function involving(Builder $query, int $userId): void
    {
        $query->where(fn (Builder $q) => $q->where('challenger_id', $userId)->orWhere('opponent_id', $userId));
    }

    /**
     * Duels between two players, either one the challenger. Unlike involving() twice, the same id twice matches only
     * a duel with that player on both sides, which a challenge never creates.
     *
     * @param  Builder<Duel>  $query
     */
    #[Scope]
    protected function betweenPlayers(Builder $query, int $userId, int $otherId): void
    {
        $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $pair) => $pair->where('challenger_id', $userId)->where('opponent_id', $otherId))
            ->orWhere(fn (Builder $pair) => $pair->where('challenger_id', $otherId)->where('opponent_id', $userId)));
    }

    protected function casts(): array
    {
        return [
            'status' => DuelStatus::class,
            'end_reason' => DuelEndReason::class,
            'started_at' => 'immutable_datetime',
            'finish_deadline_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'challenger_away_until' => 'immutable_datetime',
            'opponent_away_until' => 'immutable_datetime',
            'challenger_seen_at' => 'immutable_datetime',
            'opponent_seen_at' => 'immutable_datetime',
        ];
    }
}
