<?php

use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\CrawlerController;
use App\Http\Controllers\SpaController;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// Google sign-in, 404 without the Google keys. Above the catch-all, which would serve the SPA on these paths.
// Each route has its own counter: without a prefix they would share one with each other and with /api/auth/login.
Route::get('/auth/google/redirect', [GoogleController::class, 'redirect'])
    ->middleware('throttle:10,1,google-redirect')
    ->name('auth.google.redirect');
Route::get('/auth/google/callback', [GoogleController::class, 'callback'])
    ->middleware('throttle:10,1,google-callback')
    ->name('auth.google.callback');

// robots.txt and the sitemap vary by environment (CrawlerController); there is no static robots.txt in public/.
// They were static files: no session, cookie or CSRF middleware, so a crawler fetch sets no cookie and writes no
// `sessions` row. The global middleware (NoIndexOutsideProduction, maintenance mode) still runs.
Route::withoutMiddleware([
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    StartSession::class,
    ShareErrorsFromSession::class,
    PreventRequestForgery::class,
])->group(function (): void {
    Route::get('/robots.txt', [CrawlerController::class, 'robots'])->name('robots');
    Route::get('/sitemap.xml', [CrawlerController::class, 'sitemap'])->name('sitemap');
});

// The Vue app handles every path except the API, Sanctum, the broadcasting auth and the health check: 200 on a path
// the router has, 404 with the same shell on any other (App\Seo\SitePages).
Route::get('/{any?}', SpaController::class)
    ->where('any', '^(?!api/|api$|sanctum/|broadcasting/|up$).*$')
    ->name('spa');
