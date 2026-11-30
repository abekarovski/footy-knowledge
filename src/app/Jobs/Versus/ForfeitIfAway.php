<?php

namespace App\Jobs\Versus;

use App\Versus\DuelReferee;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * At the end of a player's reconnect window: the player is back (the mark clears), or forfeits, or both players are
 * away and the duel is abandoned. Releases itself when the queue runs it early; a cleared or declared duel is left alone.
 */
class ForfeitIfAway implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public readonly int $duelId, public readonly int $userId) {}

    public function handle(DuelReferee $referee): void
    {
        $wait = $referee->forfeitIfAway($this->duelId, $this->userId);
        if ($wait !== null) {
            $this->release($wait);
        }
    }
}
