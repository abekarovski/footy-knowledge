<?php

namespace App\Events\Realtime;

/**
 * Notifications of the player were deleted (one, all, or the rows a friend request left behind): the player's open tabs
 * and devices drop them. The payload is their ids and the unread count left.
 */
class NotificationsDeleted extends UserEvent
{
    /**
     * @param  list<string>  $ids
     */
    public function __construct(int $userId, private readonly array $ids, private readonly int $unread)
    {
        parent::__construct($userId);
    }

    public function broadcastAs(): string
    {
        return 'notification.deleted';
    }

    /**
     * @return array{ids: list<string>, unread: int}
     */
    public function broadcastWith(): array
    {
        return ['ids' => $this->ids, 'unread' => $this->unread];
    }
}
