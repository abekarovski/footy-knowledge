<?php

namespace App\Events\Realtime;

/**
 * A duel changed (started, a score or a finished round, the finish deadline, a player away or back, the result); the
 * payload is the duel as the recipient sees it (App\Versus\DuelState).
 */
class VersusDuelChanged extends UserEvent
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
        return 'versus.duel';
    }

    public function broadcastWith(): array
    {
        return $this->state;
    }
}
