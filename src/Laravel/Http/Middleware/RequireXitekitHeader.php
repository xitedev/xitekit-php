<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Laravel\Client;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\Protocol;

/**
 * Plain-JSON calls under the protocol prefix need `X-Xitekit: 1` (D24): a request without it
 * (and without `X-Inertia`) gets `400 {"message": "Bad Request"}` before routing and before any
 * access check, the same for every actor and every URL, known or not. Install it as global
 * middleware. A guarded call that carries the header is a plain-JSON client whatever its
 * `Accept` (D50, D105): `Accept` becomes `application/json`, so every refusal and validation
 * error is answered as JSON.
 */
final class RequireXitekitHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Protocol::requestUnder(Protocol::prefix(), $request)) {
            return self::through($next, $request);
        }
        if (! $request->headers->has('X-Inertia') && trim((string) $request->headers->get(Protocol::HEADER), " \t") !== '1') {
            $refusal = new JsonResponse(['message' => 'Bad Request'], 400);
            ExactHeaderBag::cacheControl($refusal, 'no-store');

            return $refusal;
        }
        if (Client::of($request) === Client::Json && ! $request->wantsJson()) {
            $request->headers->set('Accept', 'application/json');
        }

        return self::through($next, $request);
    }

    private static function through(Closure $next, Request $request): Response
    {
        $response = $next($request);
        assert($response instanceof Response);

        return $response;
    }
}
