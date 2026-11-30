<?php

namespace App\Jobs\Versus;

use App\Versus\DuelReferee;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Confirms a socket drop (or return) a few seconds after it: pulls the player's presence and marks the player away
 * from the drop, or back. The wait keeps a page reload from showing as a disconnect.
 */
class CheckPresence implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public readonly int $userId, public readonly ?int $droppedAtMs) {}

    public function handle(DuelReferee $referee): void
    {
        $referee->checkPresence($this->userId, $this->droppedAtMs === null ? null : CarbonImmutable::createFromTimestampMsUTC($this->droppedAtMs));
    }
}
