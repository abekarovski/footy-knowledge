<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The `account` middleware: a route behind it is for signed-up players, a guest gets 403. Used after auth. */
class EnsureAccount
{
    public const string MESSAGE = 'Sign up to use this.';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->guest) {
            return response()->json(['message' => self::MESSAGE], 403);
        }

        return $next($request);
    }
}
