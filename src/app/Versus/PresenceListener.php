<?php

namespace App\Versus;

use App\Jobs\Versus\CheckPresence;
use App\Models\Duel;
use Throwable;

/**
 * Runs inside the `reverb:start` process (registered in AppServiceProvider). A socket created or removed on a player's
 * private channel `users.{id}` queues a presence check a few seconds later, for a player who is in a battle. Only a
 * removed channel is a drop and carries its time; a created channel is a return (or a first subscribe) and carries
 * none, so it can clear an away mark but never starts a reconnect window. It only writes a queued job: the check
 * itself runs on the queue worker. It never throws into the websocket server.
 */
class PresenceListener
{
    public function channelCreated(string $channel): void
    {
        $this->check($channel, null);
    }

    public function channelRemoved(string $channel): void
    {
        $this->check($channel, now()->getTimestampMs());
    }

    private function check(string $channel, ?int $droppedAtMs): void
    {
        if (preg_match('/^private-users\.(\d+)$/', $channel, $match) !== 1) {
            return;
        }
        $userId = (int) $match[1];

        try {
            if (! Duel::query()->active()->involving($userId)->exists()) {
                return;
            }
            CheckPresence::dispatch($userId, $droppedAtMs)->delay(now()->addSeconds((int) config('versus.drop_check_seconds')));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
