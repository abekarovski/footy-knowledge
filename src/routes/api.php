<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AssociationsController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ConnectionsController;
use App\Http\Controllers\Api\DevConnectionsController;
use App\Http\Controllers\Api\DevStepsController;
use App\Http\Controllers\Api\DevVersusController;
use App\Http\Controllers\Api\FriendController;
use App\Http\Controllers\Api\FriendRequestController;
use App\Http\Controllers\Api\GameController;
use App\Http\Controllers\Api\GuestController;
use App\Http\Controllers\Api\LeaderboardController;
use App\Http\Controllers\Api\LongestWordController;
use App\Http\Controllers\Api\MeStatsController;
use App\Http\Controllers\Api\MeVersusStatsController;
use App\Http\Controllers\Api\MyGamesController;
use App\Http\Controllers\Api\MyVersusController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\QuickfireController;
use App\Http\Controllers\Api\RealtimePingController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SingleGameController;
use App\Http\Controllers\Api\StepsController;
use App\Http\Controllers\Api\VersusController;
use App\Http\Controllers\Api\VersusInviteController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::post('register', [AuthController::class, 'register']);
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:5,1');
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
    });
});

// A browser with no session gets a guest, so it can play without signing up (limiter: AppServiceProvider).
Route::post('guest', [GuestController::class, 'store'])->middleware('throttle:guest');

// Signed-up players only: a guest gets 403 (App\Http\Middleware\EnsureAccount).
Route::middleware(['auth:sanctum', 'account'])->group(function () {
    // The endpoints that check the current password share one counter: 5 guesses a minute, as login.
    Route::prefix('account')->group(function () {
        Route::put('name', [AccountController::class, 'updateName'])->middleware('throttle:10,1,account-name');
        Route::put('email', [AccountController::class, 'updateEmail'])->middleware('throttle:5,1,account-password');
        Route::put('password', [AccountController::class, 'updatePassword'])->middleware('throttle:5,1,account-password');
        Route::post('logout-other-devices', [AccountController::class, 'logoutOtherDevices'])
            ->middleware('throttle:5,1,account-sessions');
        Route::get('google', [AccountController::class, 'google']);
        Route::post('google-link', [AccountController::class, 'linkGoogle'])->middleware('throttle:5,1,account-password');
    });
    Route::delete('account', [AccountController::class, 'destroy'])->middleware('throttle:5,1,account-password');

    // Friends and pending friend requests. Other players appear with id and name only.
    Route::prefix('friends')->group(function () {
        Route::get('/', [FriendController::class, 'index']);
        Route::delete('{user}', [FriendController::class, 'destroy'])->whereNumber('user');
        Route::get('{user}/stats', [FriendController::class, 'stats'])->whereNumber('user');
        Route::get('requests', [FriendRequestController::class, 'index']);
        Route::get('requests/count', [FriendRequestController::class, 'count']);
        // Per player (the throttle signs with the user id when signed in); every answer counts, 422 included.
        Route::post('requests', [FriendRequestController::class, 'store'])->middleware('throttle:10,1,friend-requests');
        Route::prefix('requests/{id}')->whereNumber('id')->group(function () {
            Route::post('accept', [FriendRequestController::class, 'accept']);
            Route::post('decline', [FriendRequestController::class, 'decline']);
            Route::delete('/', [FriendRequestController::class, 'destroy']);
        });
    });

    // Versus battles are their own list and stats: they never count in the match leaderboard, the solo games list or
    // the match values of my stats; /api/me/stats carries their totals under `versus` and `form`.
    // ?opponent=<id> lists only the battles between the caller and that player (422 unless a positive integer).
    Route::get('me/versus', MyVersusController::class);
    Route::get('me/versus/stats', MeVersusStatsController::class);

    Route::get('notifications', [NotificationController::class, 'index']);
    Route::post('notifications/read', [NotificationController::class, 'read']);
    Route::delete('notifications/{id}', [NotificationController::class, 'destroy']);
    Route::delete('notifications', [NotificationController::class, 'destroyAll']);
    // The proof event: a test notification to the caller. The only notification endpoint that creates one on request.
    Route::post('realtime/ping', RealtimePingController::class)->middleware('throttle:10,1,realtime-ping');

    // Versus mode: 1v1 battles over the classic match. A battle is played through the game routes below (its play is a
    // game). An invite and a Rematch share one counter, 5 a minute per player, refused attempts included.
    Route::prefix('versus')->group(function () {
        Route::post('invites', [VersusInviteController::class, 'store'])->middleware('throttle:5,1,versus-invite');
        Route::prefix('invites/{invite}')->whereNumber('invite')->group(function () {
            Route::post('accept', [VersusInviteController::class, 'accept']);
            Route::post('decline', [VersusInviteController::class, 'decline']);
            Route::post('cancel', [VersusInviteController::class, 'cancel']);
        });

        Route::get('current', [VersusController::class, 'current']);
        Route::get('current/duel', [VersusController::class, 'duel']);
        Route::get('current/game', [VersusController::class, 'game']);
        Route::post('current/forfeit', [VersusController::class, 'forfeit']);
        // No throttle (like the game actions); 204 also with no battle, so an ending battle causes no client error.
        Route::post('heartbeat', [VersusController::class, 'heartbeat']);

        Route::get('duels/{duel}', [VersusController::class, 'show'])->whereNumber('duel');
        Route::post('duels/{duel}/rematch', [VersusInviteController::class, 'rematch'])
            ->whereNumber('duel')->middleware('throttle:5,1,versus-invite');
    });
    // Local only (404 elsewhere): fires a battle's timer now, so a local check does not wait for it.
    Route::post('dev/versus/duels/{duel}/expire', [DevVersusController::class, 'expire'])->whereNumber('duel');
});

// Every player, guests included.
Route::middleware('auth:sanctum')->group(function () {
    Route::get('leaderboard', LeaderboardController::class);
    Route::get('me/games', MyGamesController::class);
    Route::get('me/stats', MeStatsController::class);

    // One game on its own; {key} is a round's API key, resolved (and 404 when unknown) by the controller.
    Route::post('single-games', [SingleGameController::class, 'store']);
    Route::get('single-games/{key}', [SingleGameController::class, 'show']);
    Route::get('single-games/{key}/current', [SingleGameController::class, 'current']);
    Route::get('single-games/{key}/leaderboard', [SingleGameController::class, 'leaderboard']);

    Route::post('games', [GameController::class, 'store']);
    Route::get('games/current', [GameController::class, 'current']);

    // Local only (404 elsewhere): the Connections pairs of the caller's newest plays, for the browser tests.
    Route::get('dev/connections', DevConnectionsController::class);

    // Local only (404 elsewhere): the pack key and first clue of the caller's newest Step by Step plays, for the browser tests.
    Route::get('dev/steps', DevStepsController::class);

    Route::prefix('games/{game}')->whereNumber('game')->group(function () {
        Route::get('/', [GameController::class, 'show']);
        Route::post('finish', [GameController::class, 'finish']);
        // Accounts only. Per player (the prefix keeps the count apart from other throttles): far above what a player files.
        Route::post('report', [ReportController::class, 'store'])->middleware(['account', 'throttle:10,1,report']);

        Route::post('longest-word/stop', [LongestWordController::class, 'stop']);
        Route::post('longest-word/submit', [LongestWordController::class, 'submit']);
        Route::post('longest-word/accept', [LongestWordController::class, 'accept']);
        Route::post('longest-word/check', [LongestWordController::class, 'check'])->middleware('throttle:30,1,longest-word-check');

        Route::post('connections/start', [ConnectionsController::class, 'start']);
        Route::post('connections/match', [ConnectionsController::class, 'match']);
        Route::post('connections/finish', [ConnectionsController::class, 'finish']);

        Route::post('quickfire/start', [QuickfireController::class, 'start']);
        Route::post('quickfire/answer', [QuickfireController::class, 'answer']);

        Route::post('steps/start', [StepsController::class, 'start']);
        Route::post('steps/next', [StepsController::class, 'next']);
        Route::post('steps/guess', [StepsController::class, 'guess']);
        Route::post('steps/give-up', [StepsController::class, 'giveUp']);

        Route::post('associations/start', [AssociationsController::class, 'start']);
        Route::post('associations/open', [AssociationsController::class, 'open']);
        Route::post('associations/guess', [AssociationsController::class, 'guess']);
        Route::post('associations/give-up', [AssociationsController::class, 'giveUp']);
    });
});
