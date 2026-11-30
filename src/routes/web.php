<?php

use Illuminate\Support\Facades\Route;

// The Vue app handles every path except the API, Sanctum, the broadcasting auth and the health check.
Route::view('/{any?}', 'app')
    ->where('any', '^(?!api/|api$|sanctum/|broadcasting/|up$).*$')
    ->name('spa');
