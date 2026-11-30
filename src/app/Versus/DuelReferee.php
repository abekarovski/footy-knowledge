<?php

namespace App\Versus;

use App\Enums\DuelEndReason;
use App\Enums\DuelStatus;
use App\Events\Realtime\VersusDuelChanged;
use App\Game\Rounds\Rounds;
use App\Jobs\Versus\CheckPresence;
use App\Jobs\Versus\DeclareAtDeadline;
use App\Jobs\Versus\ForfeitIfAway;
use App\Models\Duel;
use App\Models\Play;
use App\Models\PlayRound;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The rules of a running duel: what a play's progress does to it, the declaration of the result (exactly once, under the
 * duel's row lock), the finish deadline, and the away and back marks of a player. Every method that changes a duel
 * locks its row itself and does nothing when the duel is no longer active, so a late job or a second call is harmless.
 *
 * Lock order here: the duel, then the plays, never a users row (the paths that lock users rows take them first, then the
 * invite, then the duel, then the plays; see CLAUDE.md).
 */
class DuelReferee
{
    public function __construct(private readonly Presence $presence) {}

    /** The duel row, locked. Call inside a transaction. */
    public function lock(int $duelId): ?Duel
    {
        return Duel::query()->lockForUpdate()->find($duelId);
    }

    /**
     * What the other player sees of a play: its total, whether it is finished and each round's score and completion.
     * Reads scores and finish times only, never a state.
     *
     * @return array{total: int, finished: bool, rounds: array<string, array{int, bool}>}
     */
    public function progress(Play $play): array
    {
        $keys = [];
        foreach (Rounds::all() as $handler) {
            $keys[$handler->game()->value] = $handler->key();
        }

        $rounds = [];
        $total = 0;
        foreach (PlayRound::query()->where('play_id', $play->id)->with('round:id,game')->get(['id', 'round_id', 'score', 'finished_at']) as $round) {
            $rounds[$keys[$round->round->game->value]] = [$round->score, $round->finished_at !== null];
            $total += $round->score;
        }
        ksort($rounds);

        return ['total' => $total, 'finished' => $play->finished_at !== null, 'rounds' => $rounds];
    }

    /**
     * After a player's action on a duel play (the duel locked, the play locked and saved). When the progress changed:
     * the first Full Time starts the finish deadline; both plays finished declares the result; otherwise both
     * players are told. Exactly one event per change.
     *
     * @param  array{total: int, finished: bool, rounds: array<string, array{int, bool}>}  $before
     */
    public function afterPlay(Duel $duel, Play $play, array $before): void
    {
        if ($this->progress($play) === $before) {
            return;
        }

        if ($play->isFinished() && ! $before['finished'] && $duel->finish_deadline_at === null) {
            $deadline = now()->startOfSecond()->addSeconds((int) config('versus.finish_seconds'))->toImmutable();
            $duel->finish_deadline_at = $deadline;
            $duel->save();
            DeclareAtDeadline::dispatch($duel->id)->delay($deadline)->afterCommit();
        }

        $unfinished = Play::query()->where('round_set_id', $duel->round_set_id)->whereNull('finished_at')->exists();
        if ($unfinished) {
            $this->broadcast($duel);
        } else {
            $this->declare($duel, DuelEndReason::Completed);
        }
    }

    /**
     * Declares the result, once. Every unfinished play finishes with the score it has. A forfeiter loses whatever the
     * totals; an abandoned duel has no winner; otherwise the higher total wins and equal totals leave no winner.
     * Does nothing (false) when the duel is not active.
     */
    public function declare(Duel $duel, DuelEndReason $reason, User|int|null $forfeiter = null): bool
    {
        $forfeiterId = $forfeiter instanceof User ? $forfeiter->id : $forfeiter;

        return DB::transaction(function () use ($duel, $reason, $forfeiterId): bool {
            $locked = $this->lock($duel->id);
            if ($locked === null || $locked->status !== DuelStatus::Active) {
                return false;
            }

            /** @var array<int, int> $totals */
            $totals = [];
            foreach (Play::query()->where('round_set_id', $locked->round_set_id)->lockForUpdate()->get() as $play) {
                if (! $play->isFinished()) {
                    $play->markFinished();
                }
                $totals[$play->user_id] = $play->total_score;
            }

            $forfeits = $forfeiterId !== null && in_array($reason, [DuelEndReason::Forfeit, DuelEndReason::Disconnect], true);
            if ($forfeits) {
                $locked->winner_id = $locked->otherPlayer($forfeiterId);
                $locked->forfeited_by = $forfeiterId;
            } elseif ($reason !== DuelEndReason::Abandoned) {
                $mine = $totals[$locked->challenger_id] ?? 0;
                $theirs = $totals[$locked->opponent_id] ?? 0;
                $locked->winner_id = match (true) {
                    $mine > $theirs => $locked->challenger_id,
                    $theirs > $mine => $locked->opponent_id,
                    default => null,
                };
            }

            $locked->status = DuelStatus::Finished;
            $locked->end_reason = $reason;
            $locked->finished_at = now()->toImmutable();
            $locked->challenger_away_until = null;
            $locked->opponent_away_until = null;
            $locked->save();
            $duel->setRawAttributes($locked->getAttributes(), true);

            $this->broadcast($locked);

            return true;
        });
    }

    /**
     * Whether the player counts as away: the socket is gone (presence false), or the last heartbeat is older than the
     * timeout. Unknown presence (null) leaves it to the heartbeat.
     */
    public function isAway(Duel $duel, int $userId, ?bool $presence): bool
    {
        if ($presence === false) {
            return true;
        }
        $seen = $duel->seenAt($userId);

        return $seen === null || $seen->addSeconds((int) config('versus.heartbeat_timeout_seconds'))->lt(now());
    }

    /**
     * Starts the reconnect window of a player: `reconnect_seconds` from $since. A window already set never moves.
     */
    public function markAway(Duel $duel, int $userId, CarbonImmutable $since): void
    {
        DB::transaction(function () use ($duel, $userId, $since): void {
            $locked = $this->lock($duel->id);
            if ($locked === null || $locked->status !== DuelStatus::Active || $locked->awayUntil($userId) !== null) {
                return;
            }

            $until = $since->startOfSecond()->addSeconds((int) config('versus.reconnect_seconds'));
            $locked->{$locked->side($userId).'_away_until'} = $until;
            $locked->save();
            ForfeitIfAway::dispatch($locked->id, $userId)->delay($until)->afterCommit();
            $this->broadcast($locked);
        });
    }

    /**
     * Clears the reconnect window of a player who is back. When the other player's window has passed but was left
     * undecided (this player's window was still running then), that window is checked at once ($checkOther).
     */
    public function markBack(Duel $duel, int $userId, bool $checkOther = true): void
    {
        DB::transaction(function () use ($duel, $userId, $checkOther): void {
            $locked = $this->lock($duel->id);
            if ($locked === null || $locked->status !== DuelStatus::Active || $locked->awayUntil($userId) === null) {
                return;
            }

            $locked->{$locked->side($userId).'_away_until'} = null;
            $locked->save();
            $this->broadcast($locked);

            $other = $locked->otherPlayer($userId);
            if ($checkOther && $locked->awayUntil($other)?->lte(now())) {
                ForfeitIfAway::dispatch($locked->id, $other)->afterCommit();
            }
        });
    }

    /**
     * Tells both players the state of the duel, after the surrounding transaction commits and from fresh rows (so a
     * player anonymised in the same transaction reads as Deleted player).
     */
    public function broadcast(Duel $duel): void
    {
        $id = $duel->id;
        DB::afterCommit(function () use ($id): void {
            $fresh = Duel::query()->with(['challenger', 'opponent'])->find($id);
            if ($fresh === null) {
                return;
            }
            foreach ([$fresh->challenger_id, (int) $fresh->opponent_id] as $userId) {
                event(new VersusDuelChanged($userId, DuelState::for($fresh, $userId)));
            }
        });
    }

    /** Declares the result when the finish deadline has passed. True when it did. */
    public function settleDeadline(Duel $duel): bool
    {
        if ($duel->status !== DuelStatus::Active || $duel->finish_deadline_at === null || $duel->finish_deadline_at->gt(now())) {
            return false;
        }

        return $this->declare($duel, DuelEndReason::Deadline);
    }

    /**
     * Applies every passed deadline of the duel (the finish deadline, a reconnect window) and returns the duel as it is
     * now. Presence is pulled before the lock, only when a reconnect window has passed.
     */
    public function settle(Duel $duel): Duel
    {
        $fresh = Duel::query()->find($duel->id);
        if ($fresh === null || ! $fresh->isActive()) {
            return $fresh ?? $duel;
        }
        if ($this->settleDeadline($fresh)) {
            return $fresh;
        }
        if ($this->overdueAway($fresh) === []) {
            return $fresh;
        }

        $presence = [];
        foreach ([$fresh->challenger_id, (int) $fresh->opponent_id] as $userId) {
            $presence[$userId] = $this->presence->isOnline($userId);
        }
        DB::transaction(function () use ($fresh, $presence): void {
            $locked = $this->lock($fresh->id);
            if ($locked !== null && $locked->isActive()) {
                $this->applyAway($locked, $presence);
            }
        });

        return Duel::query()->find($duel->id) ?? $fresh;
    }

    /**
     * The job at the end of a finish deadline. Null when done; the seconds to wait when the deadline is not reached yet.
     */
    public function declareAtDeadline(int $duelId): ?int
    {
        $duel = Duel::query()->find($duelId);
        if ($duel === null || ! $duel->isActive() || $duel->finish_deadline_at === null) {
            return null;
        }
        if ($duel->finish_deadline_at->gt(now())) {
            return $this->secondsUntil($duel->finish_deadline_at);
        }

        $this->declare($duel, DuelEndReason::Deadline);

        return null;
    }

    /**
     * The job at the end of a player's reconnect window. Null when done; the seconds to wait when it is not reached yet.
     * Settles every passed window of the duel, this player's or the other one's.
     */
    public function forfeitIfAway(int $duelId, int $userId): ?int
    {
        $duel = Duel::query()->find($duelId);
        if ($duel === null || ! $duel->isActive() || ! $duel->isPlayer($userId)) {
            return null;
        }
        $until = $duel->awayUntil($userId);
        if ($until !== null && $until->gt(now())) {
            return $this->secondsUntil($until);
        }
        // Also when this player's mark is gone: the other player's passed window may have waited for this one.
        $this->settle($duel);

        return null;
    }

    /**
     * The job that watches one player's heartbeat for the whole battle. Null when the battle is over; otherwise the
     * seconds until it should run again.
     */
    public function checkHeartbeat(int $duelId, int $userId): ?int
    {
        $timeout = (int) config('versus.heartbeat_timeout_seconds');

        return DB::transaction(function () use ($duelId, $userId, $timeout): ?int {
            $duel = $this->lock($duelId);
            if ($duel === null || ! $duel->isActive() || ! $duel->isPlayer($userId)) {
                return null;
            }
            if ($duel->awayUntil($userId) !== null) {
                return $timeout;
            }

            $due = ($duel->seenAt($userId) ?? now()->toImmutable())->addSeconds($timeout);
            if ($due->lt(now())) {
                $this->markAway($duel, $userId, $due);

                return $timeout;
            }

            return $this->secondsUntil($due);
        });
    }

    /**
     * A socket of the player was created (no drop time) or removed (the drop time): pull presence, then mark the player away (from the drop) or back.
     */
    public function checkPresence(int $userId, ?CarbonImmutable $droppedAt): void
    {
        $duel = Duel::query()->active()->involving($userId)->first();
        if ($duel === null) {
            return;
        }

        $online = $this->presence->isOnline($userId);
        DB::transaction(function () use ($duel, $userId, $online, $droppedAt): void {
            $locked = $this->lock($duel->id);
            if ($locked === null || ! $locked->isActive()) {
                return;
            }

            if (! $this->isAway($locked, $userId, $online)) {
                $this->markBack($locked, $userId);

                return;
            }
            // A dropped socket counts from the drop; a stale heartbeat from the end of its timeout. A check with no drop
            // time (a created channel) never starts a window on a closed socket: the removed channel's check carries it.
            if ($online === false && $droppedAt === null) {
                return;
            }
            $since = $online === false
                ? $droppedAt
                : ($locked->seenAt($userId) ?? $droppedAt ?? now()->toImmutable())->addSeconds((int) config('versus.heartbeat_timeout_seconds'));
            $this->markAway($locked, $userId, $since);
        });
    }

    /** After a heartbeat of a player who is marked away: clears the mark when the socket is open and the beat fresh. */
    public function clearIfBack(Duel $duel, int $userId): void
    {
        $online = $this->presence->isOnline($userId);
        DB::transaction(function () use ($duel, $userId, $online): void {
            $locked = $this->lock($duel->id);
            if ($locked !== null && $locked->isActive() && ! $this->isAway($locked, $userId, $online)) {
                $this->markBack($locked, $userId);
            }
        });
    }

    /** After a restart of the realtime server: checks both players of every active duel. */
    public function sweep(): void
    {
        $now = now()->getTimestampMs();
        foreach (Duel::query()->active()->get() as $duel) {
            foreach ([$duel->challenger_id, (int) $duel->opponent_id] as $userId) {
                CheckPresence::dispatch($userId, $now);
            }
        }
    }

    /**
     * The players whose reconnect window has passed, the earliest first.
     *
     * @return list<int>
     */
    private function overdueAway(Duel $duel): array
    {
        $overdue = [];
        foreach ([$duel->challenger_id, (int) $duel->opponent_id] as $userId) {
            $until = $duel->awayUntil($userId);
            if ($until !== null && $until->lte(now())) {
                $overdue[$userId] = $until->getTimestamp();
            }
        }
        asort($overdue);

        return array_keys($overdue);
    }

    /**
     * The first passed reconnect window decides: the player is back (the mark clears), or is away and forfeits. When
     * the other player is away too, the other's window decides: still running, nothing is decided now (that window's
     * job, the sweep or the next settle decides at its end: both still away abandons the duel, the one who came back
     * wins by the other's disconnect); passed, both are away and the duel is abandoned.
     *
     * @param  array<int, bool|null>  $presence
     */
    private function applyAway(Duel $duel, array $presence): void
    {
        foreach ($this->overdueAway($duel) as $userId) {
            if (! $this->isAway($duel, $userId, $presence[$userId] ?? null)) {
                $this->markBack($duel, $userId, false);
                $duel->refresh();

                continue;
            }

            $other = $duel->otherPlayer($userId);
            $otherUntil = $duel->awayUntil($other);
            if ($otherUntil !== null && $this->isAway($duel, $other, $presence[$other] ?? null)) {
                if ($otherUntil->gt(now())) {
                    return;
                }
                $this->declare($duel, DuelEndReason::Abandoned);

                return;
            }
            $this->declare($duel, DuelEndReason::Disconnect, $userId);

            return;
        }
    }

    private function secondsUntil(CarbonImmutable $at): int
    {
        return max(1, (int) ceil((float) $at->format('U.u') - (float) now()->format('U.u')));
    }
}
