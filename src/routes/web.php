<?php

use App\Http\Controllers\Auth\GoogleController;
use Illuminate\Support\Facades\Route;

// Google sign-in, 404 without the Google keys. Above the catch-all, which would serve the SPA on these paths.
// Each route has its own counter: without a prefix they would share one with each other and with /api/auth/login.
Route::get('/auth/google/redirect', [GoogleController::class, 'redirect'])
    ->middleware('throttle:10,1,google-redirect')
    ->name('auth.google.redirect');
Route::get('/auth/google/callback', [GoogleController::class, 'callback'])
    ->middleware('throttle:10,1,google-callback')
    ->name('auth.google.callback');

// The Vue app handles every path except the API, Sanctum, the broadcasting auth and the health check.
Route::view('/{any?}', 'app')
    ->where('any', '^(?!api/|api$|sanctum/|broadcasting/|up$).*$')
    ->name('spa');
