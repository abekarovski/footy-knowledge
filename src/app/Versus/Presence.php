<?php

namespace App\Versus;

/**
 * Whether a player has a socket open on their private channel `users.{id}` (several tabs count as one).
 */
interface Presence
{
    /**
     * True: some socket is subscribed. False: none. Null: unknown (the realtime server could not be asked).
     */
    public function isOnline(int $userId): ?bool;
}
