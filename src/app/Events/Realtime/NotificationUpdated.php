<?php

namespace App\Events\Realtime;

use App\Models\Notification;

/** A changed notification of the player (its data); the payload is the list item. */
class NotificationUpdated extends UserEvent
{
    /** @var array<string, mixed> */
    private readonly array $payload;

    public function __construct(Notification $notification)
    {
        parent::__construct((int) $notification->notifiable_id);
        $this->payload = $notification->payload();
    }

    public function broadcastAs(): string
    {
        return 'notification.updated';
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
