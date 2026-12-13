<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel skips CSRF checks while PHPUnit runs; this test-only middleware runs the
 * rest of the web stack outside the `testing` environment so the checks apply.
 */
final class EnforcedCsrf
{
    public function handle(Request $request, Closure $next): Response
    {
        $app = app();
        $env = $app['env'];
        $app['env'] = 'local';

        try {
            $response = $next($request);
            assert($response instanceof Response);

            return $response;
        } finally {
            $app['env'] = $env;
        }
    }
}
