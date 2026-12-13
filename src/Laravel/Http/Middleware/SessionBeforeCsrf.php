<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http\Middleware;

use Closure;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Laravel\Client;
use Xite\Xitekit\Laravel\Protocol;

/**
 * Takes the place of `PreventRequestForgery` in the `web` group so a plain-JSON call under the
 * protocol prefix that needs a signed-in actor checks the session first (D169 item 2): without
 * a signed-in actor it answers `401 {"message": "Unauthenticated."}`, whatever its CSRF token,
 * and never reaches a handler. Everything else is verified by `PreventRequestForgery` as usual:
 * guest endpoints (`{prefix}/auth/...` and the `xitekit.guest_prefixes`) keep CSRF first
 * (`419`, login CSRF), as do Inertia visits, form posts and every path outside the prefix. A
 * call that passes the session check still needs its CSRF token.
 */
final class SessionBeforeCsrf extends PreventRequestForgery
{
    /** @param Request $request */
    public function handle($request, Closure $next): Response
    {
        if (Client::of($request) === Client::Json && self::orders($request) && ! Auth::check()) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }

        $response = parent::handle($request, $next);
        assert($response instanceof Response);

        return $response;
    }

    /** Whether a call checks the session before CSRF (the client kind aside). */
    public static function orders(Request $request): bool
    {
        if (in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return false;
        }
        $base = Protocol::prefix();
        if (! Protocol::requestUnder($base, $request)) {
            return false;
        }
        $path = rawurldecode($request->getPathInfo());
        foreach (self::guests($base) as $guest) {
            if (Protocol::under($guest, $path) && Protocol::under($guest, $request->getPathInfo())) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private static function guests(string $base): array
    {
        $guests = [$base.'/auth'];
        $configured = config('xitekit.guest_prefixes', []);
        foreach (is_array($configured) ? $configured : [] as $prefix) {
            $guests[] = Protocol::base(is_string($prefix) ? $prefix : '', 'xitekit.guest_prefixes');
        }

        return $guests;
    }
}
