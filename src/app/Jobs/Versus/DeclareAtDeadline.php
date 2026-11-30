<?php

namespace App\Jobs\Versus;

use App\Versus\DuelReferee;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Declares a duel at its finish deadline (2 minutes after the first Full Time), with no browser open. The unfinished
 * player's score so far stands. Releases itself when the queue runs it early; a declared duel is left alone.
 */
class DeclareAtDeadline implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public readonly int $duelId) {}

    public function handle(DuelReferee $referee): void
    {
        $wait = $referee->declareAtDeadline($this->duelId);
        if ($wait !== null) {
            $this->release($wait);
        }
    }
}
