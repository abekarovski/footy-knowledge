<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Outside production (APP_ENV not production) every response Laravel sends carries X-Robots-Tag: noindex, so staging
 * and local stacks stay out of search engines. Global and first in the stack, so it also covers the 404s, the API,
 * /up and the maintenance page. Static files nginx serves itself never reach it.
 */
class NoIndexOutsideProduction
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        if (! app()->environment('production')) {
            $response->headers->set('X-Robots-Tag', 'noindex');
        }

        return $response;
    }
}
