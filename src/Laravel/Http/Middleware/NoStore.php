<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;

/**
 * Route middleware that sends every answer of the route with exactly `Cache-Control: no-store`,
 * its `422` and `429` included: put it before `PageForm` on endpoints whose answers carry
 * one-time values or sign-in state (the two-factor challenge, D76 item 8).
 */
final class NoStore
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        assert($response instanceof Response);

        return ExactHeaderBag::cacheControl($response, 'no-store');
    }
}
