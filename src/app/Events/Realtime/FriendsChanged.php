<?php

namespace App\Events\Realtime;

/**
 * A friend request of the player was sent, accepted, declined or cancelled, or one of their friendships was removed:
 * the player's open tabs and devices read their friends and requests again. Both players of the change get one. The
 * payload is the kind of change and the request's id (null for a removed friendship), never a player.
 */
class FriendsChanged extends UserEvent
{
    /**
     * @param  'sent'|'accepted'|'declined'|'cancelled'|'removed'  $change
     */
    public function __construct(int $userId, private readonly string $change, private readonly ?int $requestId)
    {
        parent::__construct($userId);
    }

    public function broadcastAs(): string
    {
        return 'friends.changed';
    }

    /**
     * @return array{change: 'sent'|'accepted'|'declined'|'cancelled'|'removed', request_id: int|null}
     */
    public function broadcastWith(): array
    {
        return ['change' => $this->change, 'request_id' => $this->requestId];
    }
}
