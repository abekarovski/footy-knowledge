<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Events\Realtime\NotificationCreated;
use App\Events\Realtime\NotificationUpdated;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of notifications: never $user->notify(), a Laravel Notification class or Notification::create
 * elsewhere. A player keeps their newest 50, so `unread` never passes the list.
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
            User::query()->whereKey($user->id)->lockForUpdate()->first();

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

    /** Marks every unread notification of the player read. Nothing is broadcast: the caller answers with the list. */
    public function markAllRead(User $user): void
    {
        $user->notifications()->reorder()->whereNull('read_at')->update(['read_at' => now()]);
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
