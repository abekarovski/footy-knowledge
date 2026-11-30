<?php

namespace App\Jobs\Versus;

use App\Versus\VersusService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Expires an invite at its expires_at, with no browser open. Dispatched with the stored deadline as its delay. A queue
 * can run it up to a second early: it then releases itself for the time left. A settled invite is left alone.
 */
class ExpireInvite implements ShouldQueue
{
    use Queueable;

    /** A release counts as an attempt, so the worker's --tries=3 would fail the job after two releases. */
    public int $tries = 5;

    public function __construct(public readonly int $inviteId) {}

    public function handle(VersusService $versus): void
    {
        $wait = $versus->expireInvite($this->inviteId);
        if ($wait !== null) {
            $this->release($wait);
        }
    }
}
