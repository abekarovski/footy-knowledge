<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Events\Realtime\NotificationCreated;
use App\Events\Realtime\NotificationsDeleted;
use App\Events\Realtime\NotificationUpdated;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of notifications: never $user->notify(), a Laravel Notification class or Notification::create
 * elsewhere. A player keeps their newest 50, so `unread` never passes the list. Rows are deleted only by the prune,
 * forget(), delete(), deleteAll() and App\Accounts\AccountDeleter. forget(), delete() and deleteAll() broadcast the
 * deleted ids (NotificationsDeleted), the prune broadcasts nothing.
 */
class Notifier
{
    public const int KEEP = 50;

    /**
     * Stores a notification for the player, prunes the older ones and broadcasts it after the commit.
     *
     * @param  array<string, scalar|null>  $data
     */
    public function send(User $user, NotificationType $type, array $data = []): Notification
    {
        return DB::transaction(function () use ($user, $type, $data): Notification {
            // One send per player at a time: the prune below reads a snapshot and must not race another send's insert.
            $this->lock($user);

            /** @var Notification $notification */
            $notification = $user->notifications()->create(['type' => $type, 'data' => $data]);

            $this->prune($user);

            event(new NotificationCreated($notification));

            return $notification;
        });
    }

    /**
     * Merges data into a stored notification (read_at stays) and broadcasts the change after the commit.
     *
     * @param  array<string, scalar|null>  $data
     */
    public function update(Notification $notification, array $data): void
    {
        DB::transaction(function () use ($notification, $data): void {
            $notification->data = array_merge($notification->data, $data);
            $notification->save();

            event(new NotificationUpdated($notification));
        });
    }

    /**
     * Sets the outcome of the player's rows of that type whose data[$key] equals the value and that have none yet (an
     * int stored in data matches its string too), and answers how many changed. A row with an outcome keeps it;
     * read_at stays. Each changed row is broadcast after the commit. Callers that hold the player's users row lock
     * keep it; the lock taken here is the same row.
     */
    public function close(User $user, NotificationType $type, string $key, int|string $value, string $outcome): int
    {
        return DB::transaction(function () use ($user, $type, $key, $value, $outcome): int {
            $this->lock($user);

            // A missing outcome and a null one are both open: told apart in PHP, not by the JSON query.
            $open = $this->matching($user, $type, $key, $value)->lockForUpdate()->get()
                ->filter(fn (Notification $notification) => ($notification->data['outcome'] ?? null) === null);

            foreach ($open as $notification) {
                $this->update($notification, ['outcome' => $outcome]);
            }

            return $open->count();
        });
    }

    /**
     * Deletes the player's rows of that type whose data[$key] equals the value (an int stored in data matches its
     * string too), broadcasts their ids after the commit and answers how many. Callers that hold the player's users
     * row lock (App\Friends\FriendGraph) keep it; the lock taken here is the same row.
     */
    public function forget(User $user, NotificationType $type, string $key, int|string $value): int
    {
        return DB::transaction(function () use ($user, $type, $key, $value): int {
            // The same lock as send(): a forget never runs between a send's insert and its prune.
            $this->lock($user);

            // A locking read, so a caller's older snapshot hides no row from the delete.
            return $this->drop($user, $this->ids($this->matching($user, $type, $key, $value)->lockForUpdate()));
        });
    }

    /**
     * Deletes one notification of the player and broadcasts it after the commit; false when the player has none with
     * that id.
     */
    public function delete(User $user, string $id): bool
    {
        return DB::transaction(function () use ($user, $id): bool {
            $this->lock($user);

            // The stored id goes out, not the asked one: the collation matches an id in another letter case too.
            return $this->drop($user, $this->ids($user->notifications()->whereKey($id)->lockForUpdate())) > 0;
        });
    }

    /** Deletes every notification of the player, broadcasts their ids in one event and answers how many. */
    public function deleteAll(User $user): int
    {
        return DB::transaction(function () use ($user): int {
            $this->lock($user);

            return $this->drop($user, $this->ids($user->notifications()->lockForUpdate()));
        });
    }

    /** Marks every unread notification of the player read. Nothing is broadcast: the caller answers with the list. */
    public function markAllRead(User $user): void
    {
        $user->notifications()->reorder()->whereNull('read_at')->update(['read_at' => now()]);
    }

    /** Locks the player's users row: the writes that insert or delete a player's rows run one after the other. */
    private function lock(User $user): void
    {
        User::query()->whereKey($user->id)->lockForUpdate()->first();
    }

    /**
     * The player's rows of that type whose data[$key] equals the value.
     *
     * @return MorphMany<Notification, User>
     */
    private function matching(User $user, NotificationType $type, string $key, int|string $value): MorphMany
    {
        return $user->notifications()->reorder()->where('type', $type)->where("data->{$key}", $value);
    }

    /**
     * @param  MorphMany<Notification, User>  $query
     * @return list<string>
     */
    private function ids(MorphMany $query): array
    {
        return array_values($query->reorder()->get(['id'])->map(fn (Notification $notification) => $notification->id)->all());
    }

    /**
     * Deletes these rows of the player and broadcasts them with the unread count left; nothing when there are none.
     * Runs only inside a transaction, after lock().
     *
     * @param  list<string>  $ids
     */
    private function drop(User $user, array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        $deleted = (int) $user->notifications()->reorder()->whereKey($ids)->delete();
        $unread = $user->notifications()->reorder()->whereNull('read_at')->count();

        event(new NotificationsDeleted($user->id, $ids, $unread));

        return $deleted;
    }

    /**
     * Deletes the rows strictly older than the KEEP-th newest (created_at, then id, both descending), never a row
     * newer than that cutoff.
     */
    private function prune(User $user): void
    {
        $cutoff = $user->notifications()->reorder()
            ->orderByDesc('created_at')->orderByDesc('id')
            ->skip(self::KEEP - 1)->take(1)->first(['id', 'created_at']);

        if ($cutoff === null) {
            return;
        }

        $user->notifications()->reorder()
            ->where(fn ($query) => $query
                ->where('created_at', '<', $cutoff->created_at)
                ->orWhere(fn ($tie) => $tie->where('created_at', $cutoff->created_at)->where('id', '<', $cutoff->id)))
            ->delete();
    }
}
