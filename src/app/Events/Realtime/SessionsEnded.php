<?php

namespace App\Events\Realtime;

/**
 * The player's other sessions ended (log out other devices, password change). Carries no data: every open tab of
 * the player checks its own session, and the ones whose session is gone leave the channel and the app.
 */
class SessionsEnded extends UserEvent
{
    public function broadcastAs(): string
    {
        return 'session.ended';
    }

    public function broadcastWith(): array
    {
        return [];
    }
}
