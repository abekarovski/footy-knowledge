<?php

namespace App\Friends;

use App\Enums\NotificationType;
use App\Events\Realtime\FriendsChanged;
use App\Models\FriendRequest;
use App\Models\Friendship;
use App\Models\User;
use App\Notifications\Notifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Friend requests and friendships. friend_requests holds pending requests only: accept, decline and cancel delete
 * the row; accept (and a send that accepts the other player's pending request) also creates the friendship and
 * deletes every request between the two in either direction. A request the caller may not answer is not found,
 * the same as an unknown or already handled one.
 *
 * Lock order: every write (send, accept, decline, cancel, remove) first locks both players' users rows, in id order,
 * and only then reads the friend_requests and friendships rows it decides on, with locking reads. Every write
 * between the same two players therefore runs one after the other and decides on what the one before committed,
 * never on an older snapshot (a cancel and the other player's send can't end in a friendship). The account delete
 * (App\Accounts\AccountDeleter) locks the deleted users rows first in the same order, so a write that waited for it
 * finds the other player gone. Locking reads of missing rows take gap locks, so two writes between different
 * players can still deadlock on an insert; the rolled back transaction runs again (ATTEMPTS).
 *
 * Notifications: a new request notifies the receiver (NotificationType::FriendRequest); an accept, and a send that
 * accepts the other player's pending request, notify the original sender (NotificationType::FriendAccepted). Accept,
 * the accepting send, decline and cancel keep the receiver's FriendRequest notification and close it with the outcome
 * accepted, declined or cancelled (Notifier::close()); a decline, a cancel and a remove notify nobody. A new request
 * first deletes the receiver's earlier FriendRequest notifications of that sender (Notifier::forget()), so a send and
 * cancel loop leaves at most one and can't fill the receiver's bell.
 *
 * The notifications are written after the friend_requests and friendships writes, through the Notifier, inside the
 * same transaction, under the users locks already held (the notified player is one of the two locked rows, so the
 * Notifier's own users lock adds no new lock). Every write that changed something also tells both players' open
 * screens (App\Events\Realtime\FriendsChanged). A refused or rolled back write changes no notification, and every
 * broadcast goes out only after the commit.
 */
class FriendGraph
{
    public const string NO_PLAYER = 'No player matches that email or id.';

    public const string SELF = 'You cannot add yourself.';

    public const string ALREADY_FRIENDS = 'You are already friends.';

    public const string PENDING = 'A request is already pending.';

    /** Runs of a write transaction: a deadlock or a lock wait timeout rolls it back and runs it again. */
    private const int ATTEMPTS = 3;

    public function __construct(private readonly Notifier $notifier) {}

    /**
     * Sends a request to the player with that email (trimmed; the users collation matches it case-insensitive) or
     * that id. When that player already has a request pending to the sender, accepts it instead.
     *
     * @return array{request: FriendRequest, accepted: bool}
     *
     * @throws ValidationException under the key player
     */
    public function send(User $from, ?string $email, ?int $userId): array
    {
        $target = $email !== null
            ? User::query()->where('email', mb_trim($email))->first()
            // Never a guest: no other player can find one (an email never matches its NULL).
            : ($userId !== null ? User::query()->where('guest', false)->find($userId) : null);
        if ($target === null) {
            $this->refuse(self::NO_PLAYER);
        }
        if ($target->id === $from->id) {
            $this->refuse(self::SELF);
        }

        return DB::transaction(function () use ($from, $target): array {
            // A player whose account was deleted since the lookup (or the caller's own) is unknown now.
            $locked = $this->lockUsers($from->id, $target->id);
            if (! $locked->contains($target->id) || ! $locked->contains($from->id)) {
                $this->refuse(self::NO_PLAYER);
            }

            if ($this->friendship($from->id, $target->id)->lockForUpdate()->first() !== null) {
                $this->refuse(self::ALREADY_FRIENDS);
            }
            if ($this->pending($from->id, $target->id)->lockForUpdate()->first() !== null) {
                $this->refuse(self::PENDING);
            }

            $theirs = $this->pending($target->id, $from->id)->lockForUpdate()->first();
            if ($theirs !== null) {
                $this->befriend($from->id, $target->id);
                $theirs->setRelation('sender', $target);
                $this->close($from, $theirs->id, 'accepted');
                $this->notifier->send($target, NotificationType::FriendAccepted, [
                    'request_id' => $theirs->id,
                    'user_id' => $from->id,
                ]);
                $this->changed('accepted', $theirs->id, $from->id, $target->id);

                return ['request' => $theirs, 'accepted' => true];
            }

            $request = FriendRequest::query()->create(['sender_id' => $from->id, 'receiver_id' => $target->id]);
            $request->setRelation('receiver', $target);
            // The flood guard: the new notification replaces the ones this sender's earlier requests left behind.
            $this->notifier->forget($target, NotificationType::FriendRequest, 'user_id', $from->id);
            $this->notifier->send($target, NotificationType::FriendRequest, [
                'request_id' => $request->id,
                'user_id' => $from->id,
            ]);
            $this->changed('sent', $request->id, $from->id, $target->id);

            return ['request' => $request, 'accepted' => false];
        }, self::ATTEMPTS);
    }

    /** Accepts a pending request addressed to the receiver; null when there is none with that id. */
    public function accept(User $receiver, int $id): ?FriendRequest
    {
        $found = $this->addressedTo($receiver, $id)->first();
        if ($found === null) {
            return null;
        }

        return DB::transaction(function () use ($receiver, $id, $found): ?FriendRequest {
            $this->lockUsers($found->sender_id, $found->receiver_id);
            $request = $this->addressedTo($receiver, $id)->with('sender:id,name')->lockForUpdate()->first();
            if ($request !== null) {
                $this->befriend($request->sender_id, $request->receiver_id);
                $this->close($receiver, $request->id, 'accepted');
                $this->notifier->send($request->sender, NotificationType::FriendAccepted, [
                    'request_id' => $request->id,
                    'user_id' => $receiver->id,
                ]);
                $this->changed('accepted', $request->id, $request->sender_id, $receiver->id);
            }

            return $request;
        }, self::ATTEMPTS);
    }

    /** Declines (deletes) a pending request addressed to the receiver; null when there is none with that id. */
    public function decline(User $receiver, int $id): ?FriendRequest
    {
        $found = $this->addressedTo($receiver, $id)->first();
        if ($found === null) {
            return null;
        }

        return DB::transaction(function () use ($receiver, $id, $found): ?FriendRequest {
            $this->lockUsers($found->sender_id, $found->receiver_id);
            $request = $this->addressedTo($receiver, $id)->with('sender:id,name')->lockForUpdate()->first();
            if ($request !== null && (bool) $request->delete()) {
                $this->close($receiver, $request->id, 'declined');
                $this->changed('declined', $request->id, $request->sender_id, $receiver->id);
            }

            return $request;
        }, self::ATTEMPTS);
    }

    /** Cancels (deletes) a pending request the sender sent; false when there is none with that id. */
    public function cancel(User $sender, int $id): bool
    {
        $found = $this->sentBy($sender, $id)->first();
        if ($found === null) {
            return false;
        }

        return DB::transaction(function () use ($sender, $id, $found): bool {
            $this->lockUsers($found->sender_id, $found->receiver_id);
            $request = $this->sentBy($sender, $id)->with('receiver:id')->lockForUpdate()->first();
            if ($request === null || ! $request->delete()) {
                return false;
            }
            $this->close($request->receiver, $request->id, 'cancelled');
            $this->changed('cancelled', $request->id, $sender->id, $request->receiver_id);

            return true;
        }, self::ATTEMPTS);
    }

    /** Ends a friendship from either side; false when the two are no friends (or the other id is unknown). */
    public function remove(User $me, int $otherId): bool
    {
        if (! $this->friendship($me->id, $otherId)->exists()) {
            return false;
        }

        return DB::transaction(function () use ($me, $otherId): bool {
            $this->lockUsers($me->id, $otherId);
            $friendship = $this->friendship($me->id, $otherId)->lockForUpdate()->first();
            if ($friendship === null || ! $friendship->delete()) {
                return false;
            }
            $this->changed('removed', null, $me->id, $otherId);

            return true;
        }, self::ATTEMPTS);
    }

    /**
     * The player's friends (id and name only), by name.
     *
     * @return Collection<int, User>
     */
    public function friends(User $me): Collection
    {
        $ids = Friendship::query()->where('user_one_id', $me->id)->pluck('user_two_id')
            ->merge(Friendship::query()->where('user_two_id', $me->id)->pluck('user_one_id'));

        return User::query()->whereIn('id', $ids)->orderBy('name')->orderBy('id')->get(['id', 'name']);
    }

    /**
     * The player's pending requests, newest first, with the other player (id and name) loaded.
     *
     * @return array{incoming: Collection<int, FriendRequest>, outgoing: Collection<int, FriendRequest>}
     */
    public function requests(User $me): array
    {
        return [
            'incoming' => FriendRequest::query()->where('receiver_id', $me->id)->with('sender:id,name')
                ->orderByDesc('created_at')->orderByDesc('id')->get(),
            'outgoing' => FriendRequest::query()->where('sender_id', $me->id)->with('receiver:id,name')
                ->orderByDesc('created_at')->orderByDesc('id')->get(),
        ];
    }

    /** The number of pending requests addressed to the player. */
    public function incomingCount(User $me): int
    {
        return FriendRequest::query()->where('receiver_id', $me->id)->count();
    }

    /**
     * Creates the friendship (unless it exists) and deletes every request between the two, in either direction.
     * Runs only after lockUsers() of the two.
     */
    private function befriend(int $a, int $b): void
    {
        if ($this->friendship($a, $b)->lockForUpdate()->first() === null) {
            [$one, $two] = Friendship::pair($a, $b);
            Friendship::query()->create(['user_one_id' => $one, 'user_two_id' => $two]);
        }
        $this->pending($a, $b)->delete();
        $this->pending($b, $a)->delete();
    }

    /** Closes the receiver's notification of an answered or cancelled request with its outcome. */
    private function close(User $receiver, int $requestId, string $outcome): void
    {
        $this->notifier->close($receiver, NotificationType::FriendRequest, 'request_id', $requestId, $outcome);
    }

    /**
     * Tells each of these players that their friends or requests changed; broadcast after the commit.
     *
     * @param  'sent'|'accepted'|'declined'|'cancelled'|'removed'  $change
     */
    private function changed(string $change, ?int $requestId, int ...$userIds): void
    {
        foreach ($userIds as $userId) {
            event(new FriendsChanged($userId, $change, $requestId));
        }
    }

    /**
     * Locks the two users rows in id order, the first statement of every write's transaction. Answers the ids of the
     * rows that still exist.
     *
     * @return SupportCollection<int, int>
     */
    private function lockUsers(int $a, int $b): SupportCollection
    {
        /** @var SupportCollection<int, int> */
        return User::query()->whereIn('id', [$a, $b])->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /**
     * @return Builder<Friendship>
     */
    private function friendship(int $a, int $b): Builder
    {
        [$one, $two] = Friendship::pair($a, $b);

        return Friendship::query()->where('user_one_id', $one)->where('user_two_id', $two);
    }

    /**
     * @return Builder<FriendRequest>
     */
    private function pending(int $from, int $to): Builder
    {
        return FriendRequest::query()->where('sender_id', $from)->where('receiver_id', $to);
    }

    /**
     * @return Builder<FriendRequest>
     */
    private function sentBy(User $sender, int $id): Builder
    {
        return FriendRequest::query()->whereKey($id)->where('sender_id', $sender->id);
    }

    /**
     * @return Builder<FriendRequest>
     */
    private function addressedTo(User $receiver, int $id): Builder
    {
        return FriendRequest::query()->whereKey($id)->where('receiver_id', $receiver->id);
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['player' => $message]);
    }
}
