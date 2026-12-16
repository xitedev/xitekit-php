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
use Xite\Xitekit\Core\Layout\SessionSettings;
use Xite\Xitekit\Laravel\Client;
use Xite\Xitekit\Laravel\Protocol;
use Xite\Xitekit\Laravel\SessionEndpoint;

/**
 * The idle-session window (D78 item 7, D161): a login session ends once `xitekit.idle.minutes`
 * have passed since its last request that extends it. The window is a last-activity mark in the
 * session, not the cookie's lifetime: Laravel writes the session back on every request, so a tab
 * that refreshes a chart every minute would otherwise stay signed in for ever.
 *
 * Requests to `xitekit.idle.passive_paths` (a path ending in `/` covers its subtree) and routes
 * behind {@see Passive} never move the mark: put every refreshing widget `url` there. The
 * notifications poll and the status call (`GET {prefix}/notifications`, `GET {prefix}/session`)
 * and the channel authorization endpoint (`xitekit.idle.channel_auth`, default
 * `/broadcasting/auth`) are always passive (D244 item 5); the keep-alive `POST {prefix}/session`
 * is always activity. An ended
 * session's page visit is redirected to `xitekit.idle.login` (`302`, `303` after a write) with
 * `Clear-Site-Data: "cache"` and a cleared Inertia history; its plain-JSON call answers `401`.
 * The session is invalidated and the remember-me cookies are dropped unless
 * `xitekit.idle.keep_remember_me` is set. Off while `xitekit.idle.minutes` is `null`.
 */
final class IdleTimeout
{
    public const string SESSION_KEY = '_xk_idle';

    /** The request attribute that carries the window to {@see SessionEndpoint}. */
    public const string STATE = '_xk_idle_state';

    /** Set by {@see SessionEndpoint::keepAlive()} on the keep-alive it answers. */
    public const string KEEP_ALIVE = '_xk_keep_alive';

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
        $path = self::normalized($request->getPathInfo());
        // A keep-alive moves the window only once SessionEndpoint answers it (CSRF passed).
        $sessionPost = $request->isMethod('POST') && self::protocolRest($path) === '/session';
        $passivePath = $sessionPost || self::isPassiveRequest($request, $path, $settings);
        $request->attributes->set(self::STATE, ['seconds' => $settings['seconds'], 'mark' => $session->get(self::SESSION_KEY), 'now' => $now]);
        $response = $next($request);
        if (! self::signedIn($session)) {
            return $response;
        }
        $keptAlive = $request->attributes->get(self::KEEP_ALIVE) === true && $response->getStatusCode() === 200;
        // A refused CSRF check (419) is no activity of the actor's.
        $active = ! $passivePath && $request->attributes->get(Passive::ATTRIBUTE) !== true && $response->getStatusCode() !== 419;
        if ($keptAlive || $active) {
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
     * @return ?array{seconds: int, login: string, passive: list<string>, keep: bool, warn: ?int, channel: ?string}
     */
    public static function settings(): ?array
    {
        $config = config('xitekit.idle', []);
        if (! is_array($config)) {
            throw new InvalidArgumentException('xitekit.idle must be an array');
        }
        $unknown = array_diff(array_keys($config), ['minutes', 'login', 'passive_paths', 'keep_remember_me', 'warn_seconds', 'channel_auth']);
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

        $warn = $config['warn_seconds'] ?? null;
        if ($warn !== null && (! is_int($warn) || $warn < SessionSettings::MIN_WARN || $warn > SessionSettings::MAX_WARN)) {
            throw new InvalidArgumentException('xitekit.idle.warn_seconds must be null or an integer from 30 to 600');
        }
        $channel = array_key_exists('channel_auth', $config) ? $config['channel_auth'] : '/broadcasting/auth';
        if ($channel !== null && (! is_string($channel) || ! str_starts_with($channel, '/'))) {
            throw new InvalidArgumentException('xitekit.idle.channel_auth must be null or a path starting with /');
        }

        /** @var list<string> $passive */
        return ['seconds' => $minutes * 60, 'login' => $login, 'passive' => $passive, 'keep' => $keep, 'warn' => $warn, 'channel' => $channel];
    }

    /**
     * `xk.session` for the shared props of a signed-in `app` page (D244): the window and the
     * warning lead (`xitekit.idle.warn_seconds`). `null` while the window is off or outside what
     * the contract admits (15 minutes to 24 hours): such a window gets no warning.
     */
    public static function sessionSettings(): ?SessionSettings
    {
        $settings = self::settings();
        if ($settings === null || ! SessionSettings::admits($settings['seconds'], $settings['warn'])) {
            return null;
        }

        return SessionSettings::make($settings['seconds'], $settings['warn']);
    }

    /** Whether the session is signed in through a session guard of `xitekit.guard`. */
    public static function signedIn(Session $session): bool
    {
        return array_any(self::sessionGuards(), static fn (SessionGuard $guard): bool => $session->get($guard->getName()) !== null);
    }

    /** @param array{passive: list<string>, channel: ?string} $settings */
    private static function isPassiveRequest(Request $request, string $path, array $settings): bool
    {
        $rest = self::protocolRest($path);
        $protocol = ($request->isMethod('GET') || $request->isMethod('HEAD'))
            && ($rest === '/notifications' || $rest === '/session');
        $channel = $settings['channel'] !== null && $path === self::normalized($settings['channel']);

        return $protocol || $channel || self::isPassivePath($request->getPathInfo(), $settings['passive']);
    }

    /** The path under the protocol prefix, `null` outside it. */
    private static function protocolRest(string $path): ?string
    {
        $prefix = Protocol::prefix();

        return str_starts_with($path, $prefix.'/') ? substr($path, strlen($prefix)) : null;
    }

    /** `$path` decoded and without trailing `/` (the router ignores them, so matching must too). */
    private static function normalized(string $path): string
    {
        $path = rtrim(rawurldecode($path), '/');

        return $path === '' ? '/' : $path;
    }

    /** @param list<string> $passive */
    private static function isPassivePath(string $path, array $passive): bool
    {
        // The router matches the decoded path: either spelling counts (only widens "passive").
        return array_any([$path, rawurldecode($path)], static fn (string $spelling): bool => array_any(
            $passive,
            static fn (string $entry): bool => str_ends_with($entry, '/') ? str_starts_with($spelling, $entry) : self::normalized($spelling) === self::normalized($entry),
        ));
    }

    /** A mark in the future, or one that is no timestamp, counts as expired. */
    private static function expired(Session $session, int $now, int $seconds): bool
    {
        $last = $session->get(self::SESSION_KEY);

        return $last !== null && (! is_int($last) || $last > $now || $now - $last >= $seconds);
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

    /** @param array{seconds: int, login: string, passive: list<string>, keep: bool, warn: ?int, channel: ?string} $settings */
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
