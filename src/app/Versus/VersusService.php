<?php

namespace App\Versus;

use App\Enums\DuelEndReason;
use App\Enums\DuelInviteStatus;
use App\Enums\DuelStatus;
use App\Enums\NotificationType;
use App\Events\Realtime\VersusInviteChanged;
use App\Game\GameService;
use App\Jobs\Versus\CheckHeartbeat;
use App\Jobs\Versus\ExpireInvite;
use App\Models\Duel;
use App\Models\DuelInvite;
use App\Models\Notification;
use App\Models\User;
use App\Notifications\Notifier;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Versus mode: invites (challenge, accept, decline, cancel, expire), the battle a player is in (forfeit, heartbeat,
 * leaving when the account is deleted). The rules of a running duel are in DuelReferee.
 *
 * Lock order everywhere: the users rows in ascending id, then the invite, then the duel, then the plays. A refused
 * request returns the refusal out of its transaction and throws it after the commit, so what the request settled on the
 * way (an invite found overdue) is kept.
 */
class VersusService
{
    public function __construct(
        private readonly GameService $games,
        private readonly DuelReferee $referee,
        private readonly Notifier $notifier,
        private readonly Presence $presence,
    ) {}

    /**
     * $player is an account email or a player id. A Rematch passes the duel it follows, so its puzzles are avoided.
     *
     * @throws VersusException
     */
    public function challenge(User $challenger, string $player, ?Duel $rematchOf = null): DuelInvite
    {
        $opponent = $this->findPlayer($player) ?? throw VersusException::noPlayer();
        if ($opponent->id === $challenger->id) {
            throw VersusException::self();
        }
        if ($rematchOf !== null && ! $rematchOf->isPlayer($challenger->id)) {
            throw VersusException::forbidden();
        }

        // Asked before the transaction: a call to the realtime server holds no lock.
        $online = $this->presence->isOnline($opponent->id);

        $result = DB::transaction(function () use ($challenger, $opponent, $online, $rematchOf): DuelInvite|VersusException {
            $live = $this->lockUsers($challenger->id, $opponent->id);
            if (! $live->has($challenger->id)) {
                throw new AuthenticationException;
            }
            if (! $live->has($opponent->id)) {
                return VersusException::noPlayer();
            }
            $this->settleOverdueInvites($challenger->id, $opponent->id);

            $refusal = match (true) {
                $this->activeDuelOf($challenger) !== null => VersusException::inBattle(),
                $this->pendingInviteOf($challenger) !== null => VersusException::waiting(),
                $this->activeDuelOf($opponent) !== null => VersusException::opponentInBattle($opponent->name),
                $this->pendingInviteOf($opponent) !== null => VersusException::busy($opponent->name),
                $online !== true => VersusException::offline($opponent->name),
                default => null,
            };
            if ($refusal !== null) {
                return $refusal;
            }

            $invite = DuelInvite::query()->create([
                'challenger_id' => $challenger->id,
                'opponent_id' => $opponent->id,
                'status' => DuelInviteStatus::Pending,
                'expires_at' => now()->startOfSecond()->addSeconds((int) config('versus.invite_seconds')),
                'rematch_of_duel_id' => $rematchOf?->id,
            ]);
            $notification = $this->notifier->send($opponent, NotificationType::Invite, [
                'invite_id' => $invite->id,
                'challenger_id' => $challenger->id,
                'outcome' => null,
            ]);
            $invite->notification_id = $notification->id;
            $invite->save();

            ExpireInvite::dispatch($invite->id)->delay($invite->expires_at)->afterCommit();
            $this->broadcastInvite($invite);

            return $invite;
        });

        return $result instanceof VersusException ? throw $result : $result;
    }

    /**
     * Accepts an invite: one duel on one round set with a play for each player, both told at the same moment.
     *
     * @throws VersusException
     */
    public function accept(DuelInvite $invite, User $user): Duel
    {
        if ($invite->opponent_id !== $user->id) {
            throw VersusException::forbidden();
        }

        $result = DB::transaction(function () use ($invite): Duel|VersusException {
            $this->lockUsers($invite->challenger_id, $invite->opponent_id);
            $locked = DuelInvite::query()->lockForUpdate()->find($invite->id);
            if ($locked === null || ! $locked->isPending()) {
                return VersusException::closed();
            }
            if ($locked->expires_at->lte(now())) {
                $this->expire($locked);

                return VersusException::closed();
            }

            $challenger = User::query()->find($locked->challenger_id);
            $opponent = User::query()->find($locked->opponent_id);
            if ($challenger === null || $opponent === null || $this->activeDuelOf($challenger) !== null || $this->activeDuelOf($opponent) !== null) {
                return VersusException::closed();
            }

            $rematchOf = $locked->rematch_of_duel_id === null ? null : Duel::query()->find($locked->rematch_of_duel_id);
            $set = $this->games->createDuel($challenger, $opponent, $rematchOf);
            $now = now()->toImmutable();
            $duel = Duel::query()->create([
                'round_set_id' => $set->id,
                'challenger_id' => $challenger->id,
                'opponent_id' => $opponent->id,
                'status' => DuelStatus::Active,
                'started_at' => $now,
                'challenger_seen_at' => $now,
                'opponent_seen_at' => $now,
            ]);

            $locked->status = DuelInviteStatus::Accepted;
            $locked->answered_at = $now;
            $locked->duel_id = $duel->id;
            $locked->save();
            $this->setOutcome($locked, 'accepted');

            $watchFrom = $now->addSeconds((int) config('versus.heartbeat_timeout_seconds'));
            foreach ([$challenger->id, $opponent->id] as $userId) {
                CheckHeartbeat::dispatch($duel->id, $userId)->delay($watchFrom)->afterCommit();
            }
            $this->broadcastInvite($locked);
            $this->referee->broadcast($duel);

            return $duel;
        });

        return $result instanceof VersusException ? throw $result : $result;
    }

    /**
     * @throws VersusException
     */
    public function decline(DuelInvite $invite, User $user): DuelInvite
    {
        if ($invite->opponent_id !== $user->id) {
            throw VersusException::forbidden();
        }

        return $this->close($invite, DuelInviteStatus::Declined, 'declined');
    }

    /**
     * @throws VersusException
     */
    public function cancel(DuelInvite $invite, User $user): DuelInvite
    {
        if ($invite->challenger_id !== $user->id) {
            throw VersusException::forbidden();
        }

        return $this->close($invite, DuelInviteStatus::Withdrawn, 'withdrawn');
    }

    /**
     * The job at the end of an invite's life. Null when done; the seconds to wait when the deadline is not reached yet.
     */
    public function expireInvite(int $inviteId): ?int
    {
        $peek = DuelInvite::query()->find($inviteId);
        if ($peek === null || ! $peek->isPending()) {
            return null;
        }

        return DB::transaction(function () use ($peek): ?int {
            $this->lockUsers($peek->challenger_id, $peek->opponent_id);
            $locked = DuelInvite::query()->lockForUpdate()->find($peek->id);
            if ($locked === null || ! $locked->isPending()) {
                return null;
            }
            if ($locked->expires_at->gt(now())) {
                return max(1, (int) ceil((float) $locked->expires_at->format('U.u') - (float) now()->format('U.u')));
            }

            $this->expire($locked);

            return null;
        });
    }

    /**
     * Ends the player's running battle as a loss for the player.
     *
     * @throws VersusException
     */
    public function forfeit(User $user): Duel
    {
        $duel = $this->activeDuelOf($user) ?? throw VersusException::noBattle();

        return $this->forfeitDuel($duel, $user);
    }

    /**
     * @throws VersusException
     */
    public function forfeitDuel(Duel $duel, User $user): Duel
    {
        $result = DB::transaction(function () use ($duel, $user): Duel|VersusException {
            $locked = $this->referee->lock($duel->id);
            if ($locked === null || ! $locked->isActive()) {
                return VersusException::over();
            }
            if (! $locked->isPlayer($user->id)) {
                return VersusException::forbidden();
            }
            $this->referee->declare($locked, DuelEndReason::Forfeit, $user);

            return $locked;
        });

        return $result instanceof VersusException ? throw $result : $result;
    }

    /**
     * Called by AccountDeleter inside its transaction, after the user row lock and before the account is anonymised:
     * the player's pending invites close (a sent one is withdrawn, a received one declined) and a running battle is
     * forfeited by the player. Everyone is told after the commit, from the anonymised rows.
     */
    public function leave(User $user): void
    {
        foreach (DuelInvite::query()->pending()->involving($user->id)->lockForUpdate()->get() as $invite) {
            $sent = $invite->challenger_id === $user->id;
            $invite->status = $sent ? DuelInviteStatus::Withdrawn : DuelInviteStatus::Declined;
            $invite->answered_at = now()->toImmutable();
            $invite->save();
            if ($sent) {
                // The invited player's entry: told after the commit, so its text already reads Deleted player.
                $id = $invite->id;
                DB::afterCommit(fn () => $this->setOutcome(DuelInvite::query()->findOrFail($id), 'withdrawn'));
            }
            $this->broadcastInvite($invite);
        }

        $duel = Duel::query()->active()->involving($user->id)->lockForUpdate()->first();
        if ($duel !== null) {
            $this->referee->declare($duel, DuelEndReason::Forfeit, $user);
        }
    }

    /** A beat of the player's client: the time is stored with one write and no lock. A player marked away may be back. */
    public function heartbeat(User $user): void
    {
        $duel = $this->activeDuelOf($user);
        if ($duel === null) {
            return;
        }

        $side = $duel->side($user->id);
        Duel::query()->whereKey($duel->id)->toBase()->update([$side.'_seen_at' => now()]);
        // Decided from the row after the write: a mark set between the read and the write (CheckHeartbeat) is cleared too.
        if (Duel::query()->whereKey($duel->id)->toBase()->value($side.'_away_until') !== null) {
            $this->referee->clearIfBack($duel, $user->id);
        }
    }

    public function activeDuelOf(User $user): ?Duel
    {
        return Duel::query()->active()->involving($user->id)->first();
    }

    public function pendingInviteOf(User $user): ?DuelInvite
    {
        return DuelInvite::query()->pending()->involving($user->id)->first();
    }

    /**
     * The invite waiting for the player (sent or received) and the running battle, both as they are right now: an
     * invite past its deadline is expired and a passed deadline of the battle is applied, so a stopped queue never
     * shows a stale state.
     *
     * @return array{0: DuelInvite|null, 1: Duel|null}
     */
    public function current(User $user): array
    {
        $invite = $this->pendingInviteOf($user);
        if ($invite !== null && $invite->expires_at->lte(now())) {
            $this->expireInvite($invite->id);
            $invite = $this->pendingInviteOf($user);
        }

        $duel = $this->activeDuelOf($user);
        if ($duel !== null) {
            $duel = $this->referee->settle($duel);
            $duel = $duel->isActive() ? $duel : null;
        }

        return [$invite, $duel];
    }

    /**
     * Expires every pending invite of these users that is past its deadline. Call inside a transaction that holds the
     * users' locks.
     */
    private function settleOverdueInvites(int ...$userIds): void
    {
        $overdue = DuelInvite::query()->pending()
            ->where('expires_at', '<=', now())
            ->where(fn ($query) => $query->whereIn('challenger_id', $userIds)->orWhereIn('opponent_id', $userIds))
            ->lockForUpdate()->get();

        foreach ($overdue as $invite) {
            $this->expire($invite);
        }
    }

    /** Expires a locked, pending invite whose deadline has passed. */
    private function expire(DuelInvite $invite): void
    {
        $invite->status = DuelInviteStatus::Expired;
        $invite->answered_at = now()->toImmutable();
        $invite->save();
        $this->setOutcome($invite, 'expired');
        $this->broadcastInvite($invite);
    }

    /**
     * Decline or cancel: the invite must be pending and not overdue (an overdue one expires instead).
     */
    private function close(DuelInvite $invite, DuelInviteStatus $to, string $outcome): DuelInvite
    {
        $result = DB::transaction(function () use ($invite, $to, $outcome): DuelInvite|VersusException {
            $this->lockUsers($invite->challenger_id, $invite->opponent_id);
            $locked = DuelInvite::query()->lockForUpdate()->find($invite->id);
            if ($locked === null || ! $locked->isPending()) {
                return VersusException::closed();
            }
            if ($locked->expires_at->lte(now())) {
                $this->expire($locked);

                return VersusException::closed();
            }

            $locked->status = $to;
            $locked->answered_at = now()->toImmutable();
            $locked->save();
            $this->setOutcome($locked, $outcome);
            $this->broadcastInvite($locked);

            return $locked;
        });

        return $result instanceof VersusException ? throw $result : $result;
    }

    /** Writes the invite's outcome into the invited player's bell entry (nothing when the entry was pruned). */
    private function setOutcome(DuelInvite $invite, string $outcome): void
    {
        if ($invite->notification_id === null) {
            return;
        }
        $notification = Notification::query()->find($invite->notification_id);
        if ($notification !== null) {
            $this->notifier->update($notification, ['outcome' => $outcome]);
        }
    }

    /** Tells both players the invite's state, after the commit and from fresh rows. */
    private function broadcastInvite(DuelInvite $invite): void
    {
        $id = $invite->id;
        DB::afterCommit(function () use ($id): void {
            $fresh = DuelInvite::query()->with(['challenger', 'opponent'])->find($id);
            if ($fresh === null) {
                return;
            }
            foreach ([$fresh->challenger_id, $fresh->opponent_id] as $userId) {
                event(new VersusInviteChanged($userId, InviteState::for($fresh, $userId)));
            }
        });
    }

    /**
     * The live users of the ids, locked in ascending id order, keyed by id.
     *
     * @return Collection<int, User>
     */
    private function lockUsers(int ...$ids): Collection
    {
        return User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /** Digits are a player id, anything else an account email (the users collation matches it case-insensitively). */
    private function findPlayer(string $player): ?User
    {
        $player = mb_trim($player);
        if ($player === '') {
            return null;
        }
        if (ctype_digit($player)) {
            // Never a guest: no other player can find one (an email never matches its NULL).
            return mb_strlen($player) > 18 ? null : User::query()->where('guest', false)->find((int) $player);
        }

        return User::query()->where('email', $player)->first();
    }
}
