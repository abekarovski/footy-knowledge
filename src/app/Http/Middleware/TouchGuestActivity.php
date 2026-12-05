<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps users.last_seen_at of a guest, which guests:prune reads: stamped on an API request of the guest, at most once
 * an hour. Accounts are never written.
 */
class TouchGuestActivity
{
    private const int HOURS = 1;

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Read after the request: only then has the route's auth middleware named the player.
        $user = $request->user();
        if ($user instanceof User && $user->guest
            && ($user->last_seen_at === null || $user->last_seen_at->lt(now()->subHours(self::HOURS)))) {
            // The query builder: updated_at stays.
            DB::table('users')->where('id', $user->id)->update(['last_seen_at' => now()]);
        }

        return $response;
    }
}
