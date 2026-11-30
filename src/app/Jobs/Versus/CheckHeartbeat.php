<?php

namespace App\Jobs\Versus;

use App\Versus\DuelReferee;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Watches one player's heartbeat for the whole battle: marks the player away ten seconds after the last beat, and
 * releases itself until the next beat is due. One job per player per battle.
 *
 * It releases itself again and again, and a release counts as an attempt: $tries = 0 is unlimited and the property wins
 * over the worker's --tries=3. $maxExceptions still stops a job that really fails.
 */
class CheckHeartbeat implements ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $maxExceptions = 3;

    public function __construct(public readonly int $duelId, public readonly int $userId) {}

    public function handle(DuelReferee $referee): void
    {
        $wait = $referee->checkHeartbeat($this->duelId, $this->userId);
        if ($wait !== null) {
            $this->release($wait);
        }
    }
}
