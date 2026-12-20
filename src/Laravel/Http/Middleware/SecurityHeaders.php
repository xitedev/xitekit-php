<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\Protocol;
use Xite\Xitekit\Laravel\SecurityHeadersPolicy;

/**
 * Security headers on every response, secure by default (XIT-154, D74, D133). Per request it
 * draws a 32-character nonce, hands it to Vite (`Vite::useCspNonce`, so `@vite` tags and
 * `Vite::cspNonce()` carry it) and sends the policy's headers. A header the handler already set
 * is kept, unless the policy strengthens: then a weaker value is replaced and a CSP is added
 * next to the handler's. Static files keep their own `Cache-Control`. Two rules hold whatever
 * the handler set: a child form's call (`X-Xitekit-Parent`) is exactly `no-store` (D131), and
 * an answer cached privately with `max-age` also varies on `Cookie` (D56). Install it as global
 * middleware, so a `400` or a `404` carries the headers too.
 */
final class SecurityHeaders
{
    /**
     * A request attribute: when `true`, the answer also gets `Content-Security-Policy:
     * frame-ancestors 'none'` (a policy of its own, so it narrows whatever else applies) and
     * `X-Frame-Options: DENY`, such as the MCP consent page (D241 item 6).
     */
    public const string DENY_FRAMING = 'xitekit.deny_framing';

    /** Bytes of the per-request CSP nonce (sent as 32 hex digits). */
    private const int NONCE_BYTES = 16;

    /** Symfony's own `Cache-Control` when the handler set none. */
    private const array FRAMEWORK_CACHE_CONTROL = ['no-cache, private', 'private, must-revalidate'];

    public function __construct(private readonly SecurityHeadersPolicy $policy) {}

    public function handle(Request $request, Closure $next): Response
    {
        $nonce = null;
        if ($this->policy->csp !== null) {
            // Straight from random_bytes: Str::random can be swapped by test helpers.
            $nonce = bin2hex(random_bytes(self::NONCE_BYTES));
            Vite::useCspNonce($nonce);
        }
        $childCall = $request->headers->has(Protocol::PARENT_HEADER);
        $static = in_array($request->getMethod(), ['GET', 'HEAD'], true) && $this->policy->isStaticPath($request->getPathInfo());
        /** @var Response $response */
        $response = $next($request);
        $static = $static && self::looksLikeAFile($response);
        // A redirect has no body (`docs/fixtures.md`): Laravel's HTML "Redirecting to …" page
        // repeats the target and is never read by a browser.
        if ($response->isRedirection() && $response->headers->has('Location')
            && ! $response instanceof StreamedResponse && ! $response instanceof BinaryFileResponse) {
            $response->setContent('');
            foreach (['Content-Type', 'Content-Length', 'ETag'] as $name) {
                $response->headers->remove($name);
            }
        }
        $succeeded = $response->isSuccessful() || $response->getStatusCode() === 304;
        $headers = $response->headers;
        foreach ($this->policy->headers($nonce) as [$name, $value]) {
            $existing = $this->existing($response, $name);
            if ($static && $name === 'cache-control') {
                if ($existing !== []) {
                    continue;
                }
                if ($succeeded) {
                    if ($this->policy->staticCacheControl === null) {
                        continue;
                    }
                    $value = $this->policy->staticCacheControl;
                }
            }
            if ($existing === []) {
                $headers->set($name, $value);

                continue;
            }
            if (! $this->policy->strengthen) {
                continue;
            }
            if ($name === 'x-content-type-options') {
                $headers->set($name, $value);

                continue;
            }
            match (SecurityHeadersPolicy::strengthen($name, $existing, $value)) {
                'replace' => $headers->set($name, $value),
                'add' => $headers->set($name, $value, false),
                default => null,
            };
        }
        if ($request->attributes->get(self::DENY_FRAMING) === true) {
            $headers->set('content-security-policy', "frame-ancestors 'none'", false);
            $headers->set('x-frame-options', 'DENY');
        }
        if ($childCall) {
            // Exactly `no-store` (D131).
            ExactHeaderBag::cacheControl($response, 'no-store');
            $headers = $response->headers;
        }
        // A browser cache may keep any answer with `max-age` that is not `no-store` or `public`;
        // tie it to the session cookie.
        $directives = SecurityHeadersPolicy::directives(implode(',', $this->existing($response, 'cache-control')), ',');
        $cachedPrivately = SecurityHeadersPolicy::hasDirective($directives, 'max-age')
            && ! SecurityHeadersPolicy::hasDirective($directives, 'no-store')
            && ! SecurityHeadersPolicy::hasDirective($directives, 'public');
        $variesOnCookie = false;
        foreach ($headers->all('vary') as $line) {
            foreach (explode(',', (string) $line) as $name) {
                $name = trim($name);
                $variesOnCookie = $variesOnCookie || $name === '*' || strcasecmp($name, 'cookie') === 0;
            }
        }
        if ($cachedPrivately && ! $variesOnCookie) {
            $headers->set('vary', 'Cookie', false);
        }

        return $response;
    }

    /**
     * The values the handler set for `$name`, in order. Symfony computes a `Cache-Control` when
     * none was set; that one counts as unset.
     *
     * @return list<string>
     */
    private function existing(Response $response, string $name): array
    {
        $values = array_map(strval(...), $response->headers->all($name));
        if ($name === 'cache-control' && count($values) === 1 && in_array($values[0], self::FRAMEWORK_CACHE_CONTROL, true)) {
            return [];
        }

        return $values;
    }

    /**
     * Whether an answer on a static path is a file, not a page or a call answered by a route
     * there: no cookie, not HTML or JSON, and a validator (`Last-Modified` or `ETag`).
     */
    private static function looksLikeAFile(Response $response): bool
    {
        $type = strtolower((string) $response->headers->get('content-type'));

        return $response->headers->getCookies() === []
            && ! str_starts_with($type, 'text/html')
            && ! str_contains($type, 'json')
            && ($response->headers->has('last-modified') || $response->headers->has('etag'));
    }
}
