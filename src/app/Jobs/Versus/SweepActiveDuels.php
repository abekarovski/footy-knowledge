<?php

namespace App\Jobs\Versus;

use App\Versus\DuelReferee;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** After a restart of the realtime server: checks the presence of both players of every active duel. */
class SweepActiveDuels implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function handle(DuelReferee $referee): void
    {
        $referee->sweep();
    }
}
