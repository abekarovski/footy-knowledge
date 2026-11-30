<?php

namespace App\Events\Realtime;

use App\Models\Notification;

/** A new notification of the player; the payload is the list item. */
class NotificationCreated extends UserEvent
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
        return 'notification.created';
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
