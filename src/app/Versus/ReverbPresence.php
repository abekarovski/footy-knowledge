<?php

namespace App\Versus;

use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Support\Facades\Broadcast;
use Throwable;

/**
 * Presence pulled from the Reverb server's channel API (GET /apps/{id}/channels/{channel}), the same API the
 * broadcasts use. An answer that cannot be read or a server that cannot be reached is "unknown", never "offline".
 */
class ReverbPresence implements Presence
{
    public function isOnline(int $userId): ?bool
    {
        try {
            $broadcaster = Broadcast::connection('reverb');
            if (! $broadcaster instanceof PusherBroadcaster) {
                return null;
            }

            $channel = $broadcaster->getPusher()->get('/channels/private-users.'.$userId);
            if (! is_object($channel) && ! is_array($channel)) {
                return null;
            }
            $occupied = is_array($channel) ? ($channel['occupied'] ?? null) : ($channel->occupied ?? null);

            return is_bool($occupied) ? $occupied : null;
        } catch (Throwable) {
            return null;
        }
    }
}
