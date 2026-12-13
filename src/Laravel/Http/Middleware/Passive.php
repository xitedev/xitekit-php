<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware for requests that are not user activity (D78 item 7, D161): they never move
 * the idle window of {@see IdleTimeout}. A backstop for routes a browser calls on a timer;
 * prefer `xitekit.idle.passive_paths`, which also covers answers of middleware outside the route.
 */
final class Passive
{
    public const string ATTRIBUTE = '_xk_passive';

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(self::ATTRIBUTE, true);

        return $next($request);
    }
}
