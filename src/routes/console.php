<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Run by the scheduler service (schedule:work), in maintenance mode too: the app can stay in it for a long time.
Schedule::command('guests:prune')->daily()->evenInMaintenanceMode();
