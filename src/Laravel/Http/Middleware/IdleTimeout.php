<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http\Middleware;

use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Date;
use Inertia\Inertia;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Laravel\Client;

/**
 * The idle-session window (D78 item 7, D161): a login session ends once `xitekit.idle.minutes`
 * have passed since its last request that extends it. The window is a last-activity mark in the
 * session, not the cookie's lifetime: Laravel writes the session back on every request, so a tab
 * that refreshes a chart every minute would otherwise stay signed in for ever.
 *
 * Requests to `xitekit.idle.passive_paths` (a path ending in `/` covers its subtree) and routes
 * behind {@see Passive} never move the mark: put every refreshing widget `url` there. An ended
 * session's page visit is redirected to `xitekit.idle.login` (`302`, `303` after a write) with
 * `Clear-Site-Data: "cache"` and a cleared Inertia history; its plain-JSON call answers `401`.
 * The session is invalidated and the remember-me cookies are dropped unless
 * `xitekit.idle.keep_remember_me` is set. Off while `xitekit.idle.minutes` is `null`.
 */
final class IdleTimeout
{
    public const string SESSION_KEY = '_xk_idle';

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $settings = self::settings();
        if ($settings === null || ! $request->hasSession()) {
            return $next($request);
        }
        $session = $request->session();
        $now = Date::now()->getTimestamp();
        $wasSignedIn = self::signedIn($session);
        if ($wasSignedIn && self::expired($session, $now, $settings['seconds'])) {
            return self::signOut($request, $session, $settings);
        }
        $passivePath = self::isPassivePath($request->getPathInfo(), $settings['passive']);
        $response = $next($request);
        if (! self::signedIn($session)) {
            return $response;
        }
        if (! $passivePath && $request->attributes->get(Passive::ATTRIBUTE) !== true) {
            $session->put(self::SESSION_KEY, $now);

            return $response;
        }
        if (! $wasSignedIn || ! $session->has(self::SESSION_KEY) || self::expired($session, $now, $settings['seconds'])) {
            return self::signOut($request, $session, $settings);
        }

        return $response;
    }

    /**
     * The checked `xitekit.idle` settings, `null` while the window is off. Throws on a bad one.
     *
     * @return ?array{seconds: int, login: string, passive: list<string>, keep: bool}
     */
    public static function settings(): ?array
    {
        $config = config('xitekit.idle', []);
        if (! is_array($config)) {
            throw new InvalidArgumentException('xitekit.idle must be an array');
        }
        $unknown = array_diff(array_keys($config), ['minutes', 'login', 'passive_paths', 'keep_remember_me']);
        if ($unknown !== []) {
            throw new InvalidArgumentException('xitekit.idle has unknown keys: '.implode(', ', $unknown));
        }
        $minutes = $config['minutes'] ?? null;
        if ($minutes === null) {
            return null;
        }
        if (! is_int($minutes) || $minutes < 1 || $minutes > 1440) {
            throw new InvalidArgumentException('xitekit.idle.minutes must be null or an integer from 1 to 1440');
        }
        $login = $config['login'] ?? '/login';
        if (! is_string($login) || ! Href::isLocal($login)) {
            throw new InvalidArgumentException('xitekit.idle.login must be a local page path');
        }
        $passive = $config['passive_paths'] ?? [];
        if (! is_array($passive) || ! array_is_list($passive)
            || ! array_all($passive, static fn (mixed $path): bool => is_string($path) && str_starts_with($path, '/'))) {
            throw new InvalidArgumentException('xitekit.idle.passive_paths must be a list of paths starting with /');
        }
        $keep = $config['keep_remember_me'] ?? false;
        if (! is_bool($keep)) {
            throw new InvalidArgumentException('xitekit.idle.keep_remember_me must be a boolean');
        }

        /** @var list<string> $passive */
        return ['seconds' => $minutes * 60, 'login' => $login, 'passive' => $passive, 'keep' => $keep];
    }

    /** @param list<string> $passive */
    private static function isPassivePath(string $path, array $passive): bool
    {
        // The router matches the decoded path: either spelling counts (only widens "passive").
        return array_any([$path, rawurldecode($path)], static fn (string $spelling): bool => array_any(
            $passive,
            static fn (string $entry): bool => str_ends_with($entry, '/') ? str_starts_with($spelling, $entry) : $spelling === $entry,
        ));
    }

    /** A mark in the future, or one that is no timestamp, counts as expired. */
    private static function expired(Session $session, int $now, int $seconds): bool
    {
        $last = $session->get(self::SESSION_KEY);

        return $last !== null && (! is_int($last) || $last > $now || $now - $last >= $seconds);
    }

    /** Signed in through a session guard of `xitekit.guard`, read from the session alone. */
    private static function signedIn(Session $session): bool
    {
        return array_any(self::sessionGuards(), static fn (SessionGuard $guard): bool => $session->get($guard->getName()) !== null);
    }

    /** @return list<SessionGuard> */
    private static function sessionGuards(): array
    {
        $guards = [];
        foreach (SessionBeforeCsrf::guards() as $name) {
            $guard = Auth::guard($name);
            if ($guard instanceof SessionGuard) {
                $guards[] = $guard;
            }
        }

        return $guards;
    }

    /** @param array{seconds: int, login: string, passive: list<string>, keep: bool} $settings */
    private static function signOut(Request $request, Session $session, array $settings): Response
    {
        $session->invalidate();
        $session->regenerateToken();
        $readOnly = $request->isMethod('GET') || $request->isMethod('HEAD');
        $client = Client::of($request);
        if ($client === Client::Json) {
            $response = new JsonResponse(['message' => 'Unauthenticated.'], 401);
            $response->headers->set('Cache-Control', 'no-store, private');
        } else {
            if ($client === Client::Inertia) {
                Inertia::clearHistory();
            }
            $response = new RedirectResponse($settings['login'], $readOnly ? 302 : 303);
            $response->headers->set('Clear-Site-Data', '"cache"');
        }
        if (! $settings['keep']) {
            foreach (self::sessionGuards() as $guard) {
                $response->headers->setCookie(Cookie::forget($guard->getRecallerName()));
            }
        }

        return $response;
    }
}
