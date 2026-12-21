<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\ChangeLog\Origin;
use Xite\Xitekit\Laravel\ChangeLog\Origins;

/**
 * Logs the writes of a route group under one origin (D249 item 5): `xitekit.change-log-origin:api`
 * on the application's API routes (`ui` is already set for page routes and `/_xk/` calls by
 * `HandleXitekitRequests`). The origin comes from the route declaration, never from the request.
 */
final class ChangeLogOrigin
{
    /** @throws InvalidArgumentException for an origin a route cannot claim */
    public function handle(Request $request, Closure $next, string $origin = 'api'): Response
    {
        $claimed = match ($origin) {
            'api' => Origin::Api,
            'ui' => Origin::Ui,
            default => throw new InvalidArgumentException("xitekit.change-log-origin takes `api` or `ui`, not `{$origin}`"),
        };

        /** @var Response */
        return Origins::run($claimed, static fn (): mixed => $next($request));
    }
}
