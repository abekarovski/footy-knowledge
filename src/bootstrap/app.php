<?php

use App\Http\Middleware\EnsureAccount;
use App\Http\Middleware\NoIndexOutsideProduction;
use App\Http\Middleware\TouchGuestActivity;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Traefik terminates TLS: trust its X-Forwarded-* headers so URLs and secure cookies use https.
        $middleware->trustProxies(at: '*');
        // Sanctum SPA auth: requests from SANCTUM_STATEFUL_DOMAINS get the session and CSRF middleware.
        $middleware->statefulApi();
        // Outside production every response carries X-Robots-Tag: noindex; first, so it also wraps the maintenance 503.
        $middleware->prepend(NoIndexOutsideProduction::class);
        // `account`: routes a guest may not use.
        $middleware->alias(['account' => EnsureAccount::class]);
        // Guests are pruned when not seen for 30 days (guests:prune).
        $middleware->appendToGroup('api', TouchGuestActivity::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
