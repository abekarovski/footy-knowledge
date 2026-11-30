<?php

namespace App\Events\Realtime;

/**
 * A versus invite changed (created, accepted, declined, withdrawn or expired); the payload is the invite as the
 * recipient sees it (App\Versus\InviteState).
 */
class VersusInviteChanged extends UserEvent
{
    /**
     * @param  array<string, mixed>  $state
     */
    public function __construct(int $userId, private readonly array $state)
    {
        parent::__construct($userId);
    }

    public function broadcastAs(): string
    {
        return 'versus.invite';
    }

    public function broadcastWith(): array
    {
        return $this->state;
    }
}
