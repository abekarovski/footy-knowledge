<?php

namespace App\Models;

use App\Enums\DuelInviteStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A challenge to a duel. It lives 15 seconds (config versus.invite_seconds). Only an accepted invite has a duel.
 * The player relations include soft deleted users, who read as User::DELETED_NAME.
 *
 * @property int $id
 * @property int $challenger_id
 * @property int $opponent_id
 * @property DuelInviteStatus $status
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $answered_at
 * @property int|null $duel_id
 * @property int|null $rematch_of_duel_id
 * @property string|null $notification_id the invited player's bell entry (no foreign key: it may be pruned)
 */
#[Fillable([
    'challenger_id', 'opponent_id', 'status', 'expires_at', 'answered_at', 'duel_id', 'rematch_of_duel_id',
    'notification_id',
])]
class DuelInvite extends Model
{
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
     * @return BelongsTo<Duel, $this>
     */
    public function duel(): BelongsTo
    {
        return $this->belongsTo(Duel::class);
    }

    public function isPending(): bool
    {
        return $this->status === DuelInviteStatus::Pending;
    }

    public function isPlayer(int $userId): bool
    {
        return $userId === $this->challenger_id || $userId === $this->opponent_id;
    }

    /** The other player's id. */
    public function otherPlayer(int $userId): int
    {
        return $userId === $this->challenger_id ? $this->opponent_id : $this->challenger_id;
    }

    /**
     * @param  Builder<DuelInvite>  $query
     */
    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->where('status', DuelInviteStatus::Pending);
    }

    /**
     * Invites the user sent or received.
     *
     * @param  Builder<DuelInvite>  $query
     */
    #[Scope]
    protected function involving(Builder $query, int $userId): void
    {
        $query->where(fn (Builder $q) => $q->where('challenger_id', $userId)->orWhere('opponent_id', $userId));
    }

    protected function casts(): array
    {
        return [
            'status' => DuelInviteStatus::class,
            'expires_at' => 'immutable_datetime',
            'answered_at' => 'immutable_datetime',
        ];
    }
}
