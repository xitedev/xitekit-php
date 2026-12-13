<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http\Middleware;

use Closure;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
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
 * call that passes the session check still needs its CSRF token. The signed-in check asks the
 * guards of `xitekit.guard` (the default guard when `null`).
 */
final class SessionBeforeCsrf extends PreventRequestForgery
{
    /** @param Request $request */
    public function handle($request, Closure $next): Response
    {
        if (Client::of($request) === Client::Json && self::orders($request) && ! self::signedIn()) {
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

    /**
     * The guest prefixes: `{prefix}/auth` and the `xitekit.guest_prefixes`, each strictly under
     * the protocol prefix. Throws on a bad setting (checked at start-up too).
     *
     * @return list<string>
     */
    public static function guests(string $base): array
    {
        $guests = [$base.'/auth'];
        $configured = config('xitekit.guest_prefixes', []);
        if (! is_array($configured) || ! array_is_list($configured)) {
            throw new InvalidArgumentException('xitekit.guest_prefixes must be a list of paths');
        }
        foreach ($configured as $prefix) {
            $guest = Protocol::base(is_string($prefix) ? $prefix : '', 'xitekit.guest_prefixes');
            if (! str_starts_with($guest, $base.'/')) {
                throw new InvalidArgumentException("xitekit.guest_prefixes: `{$guest}` is not under `{$base}/`");
            }
            $guests[] = $guest;
        }

        return $guests;
    }

    /**
     * The guards that tell whether a call is signed in: `xitekit.guard` as a name or a list of
     * names, `[null]` (the default guard) when unset. Throws on a bad setting.
     *
     * @return non-empty-list<?string>
     */
    public static function guards(): array
    {
        $configured = config('xitekit.guard');
        $guards = match (true) {
            $configured === null => [null],
            is_string($configured) && $configured !== '' => [$configured],
            is_array($configured) && $configured !== [] && array_is_list($configured)
                && array_all($configured, static fn (mixed $guard): bool => is_string($guard) && $guard !== '') => $configured,
            default => throw new InvalidArgumentException('xitekit.guard must be null, a guard name or a list of guard names'),
        };
        /** @var non-empty-list<?string> $guards */

        return $guards;
    }

    private static function signedIn(): bool
    {
        return array_any(self::guards(), static fn (?string $guard): bool => Auth::guard($guard)->check());
    }
}
