<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Drops the `X-Inertia-Error-Bag` request header (D51): a xitekit page never uses a named error
 * bag, and Inertia would otherwise nest `errors` under the name a client asks for, which
 * `page.schema.json#/$defs/errors` does not allow. Put it before the Inertia middleware.
 */
final class IgnoreErrorBag
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->remove('X-Inertia-Error-Bag');

        $response = $next($request);
        assert($response instanceof Response);

        return $response;
    }
}
