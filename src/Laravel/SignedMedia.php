<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;

/**
 * Signed media URLs (D134): the one grant allowed in a URL, for media a session-checked page
 * cannot fetch with the session alone. A URL lives at most {@see MAX_MINUTES}, names the media
 * in its path and carries `expires` and `signature` in its query; the signature is HMAC-SHA256
 * over the host and the raw target under a key derived from `APP_KEY`, the signed-in actor and
 * the login session's secret ({@see Sealing}), so neither appears in the URL. Another media, an
 * altered, missing or extra parameter, a request without the session cookie, a new login session
 * (the provider replaces the secret at each sign-in and sign-out), another actor and an expired
 * URL all fail {@see verified}.
 *
 * Issue URLs only in an answer to an actor who may see the field and the media, and mark that
 * answer with {@see answer} (`no-store`). The media route (outside `/_xk/`, on the `web` group so
 * the session starts, off `auth`) verifies first, then re-checks the record's scope and the
 * ability as the D130 endpoint does, and answers {@see file} or, for every refusal,
 * {@see Media::notFound()}. Never log the query of a media request (access log, traces and error
 * reports included). Issue and media requests must see the same host and port. The actor is
 * `$request->user()` of the default guard: set the guard of the admin area as the request's
 * default on both routes, or no URL verifies (fail closed).
 *
 * ```php
 * $url = SignedMedia::minutes(5)->url($request, '/media/'.$media->id);
 *
 * // the media route
 * $signed = SignedMedia::minutes(5)->verified($request);
 * if ($signed === null || ! $reached) {
 *     return Media::notFound();
 * }
 * return SignedMedia::file($request, $signed, $bytes, $media->mime_type, $media->file_name);
 * ```
 */
final readonly class SignedMedia
{
    /** The longest lifetime of a signed media URL (D134 item 1, D171). */
    public const int MAX_MINUTES = 15;

    /** Keeps the signing key apart from every other key derived from `APP_KEY`. */
    private const string PURPOSE = 'xitekit signed media v1';

    private function __construct(private int $seconds) {}

    /** URLs that live `$minutes`, clamped to 1 to {@see MAX_MINUTES}. */
    public static function minutes(int $minutes): self
    {
        return new self(max(1, min($minutes, self::MAX_MINUTES)) * 60);
    }

    /**
     * A signed URL for the local media `$path` (no query, no fragment, printable ASCII exactly as
     * the browser will send it: the router's decoding plays no part), bound to this request's
     * host, its signed-in actor and login session, refused from now plus the lifetime on.
     *
     * @throws InvalidArgumentException when `$path` is not a plain local path
     * @throws LogicException without a signed-in actor, a session or `APP_KEY`
     */
    public function url(Request $request, string $path): string
    {
        if (! str_starts_with($path, '/') || str_starts_with($path, '//') || preg_match('/^[\x21-\x7E]+$/D', $path) !== 1 || strpbrk($path, '?#\\') !== false) {
            throw new InvalidArgumentException('SignedMedia::url: the media path is not a plain local path');
        }
        $actor = Sealing::actorOf($request) ?? throw new LogicException('SignedMedia::url: no signed-in actor');
        $secret = (string) Sealing::loginSecret($request, true);
        $unsigned = $path.'?expires='.(Date::now()->getTimestamp() + $this->seconds);

        return $unsigned.'&signature='.self::signature($request, $unsigned, $actor, $secret);
    }

    /**
     * This request's signed URL when it is a live URL this signer issued to the signed-in actor
     * in the request's login session, unaltered: the raw query exactly `expires` then
     * `signature`, nothing else. Null for every other request, with or without a session.
     */
    public function verified(Request $request): ?VerifiedMedia
    {
        // Path and query from the one request target; a rewrite that changed the query the
        // server reports is refused, so no dropped or added parameter verifies.
        [$path, $query] = array_pad(explode('?', $request->getRequestUri(), 2), 2, null);
        if ($query === null || $query !== Tables::raw($request)) {
            return null;
        }
        if (preg_match('/^expires=([1-9][0-9]{0,11})&signature=([^&]*)$/D', $query, $match) !== 1) {
            return null;
        }
        $actor = Sealing::actorOf($request);
        $secret = $request->hasSession() ? Sealing::loginSecret($request, false) : null;
        if ($actor === null || $secret === null) {
            return null;
        }
        $until = (int) $match[1];
        try {
            // The signature before the clock, so a live-looking refusal costs the same either way.
            $signed = hash_equals(self::signature($request, $path.'?expires='.$match[1], $actor, $secret), $match[2]);
        } catch (SuspiciousOperationException) {
            // A malformed `Host` is one more refusal, not an error page.
            return null;
        }
        $now = Date::now()->getTimestamp();

        return $signed && $now < $until && $until <= $now + $this->seconds ? new VerifiedMedia($until) : null;
    }

    /** An answer that carries signed URLs: `Cache-Control` exactly `no-store` (D134 item 4). */
    public static function answer(Response $response): Response
    {
        return ExactHeaderBag::cacheControl($response, 'no-store');
    }

    /**
     * The answer of a verified signed URL whose record and ability were re-checked:
     * {@see Media::answer()} (the whole file, a part for one satisfiable `Range` of a `GET`,
     * headers only for a `HEAD`, D217) plus `Referrer-Policy: no-referrer`, so a file opened from
     * it never sends the URL on (D134 item 3). `$signed` is the proof the URL verified; a proof
     * past its expiry answers {@see Media::notFound()}.
     *
     * @throws InvalidArgumentException as {@see Media::answer()}
     */
    public static function file(Request $request, VerifiedMedia $signed, string $bytes, string $mime, string $name): Response
    {
        // PHP has no friend classes: a hand-made proof past its expiry is still refused.
        if ($signed->until <= Date::now()->getTimestamp()) {
            return Media::notFound();
        }
        $response = Media::answer($request, $bytes, $mime, $name);
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /** HMAC-SHA256 of the host and the unsigned target, each framed by its length, unpadded base64url. */
    private static function signature(Request $request, string $unsigned, string $actor, string $secret): string
    {
        $mac = hash_hmac('sha256', Sealing::framed([$request->getHttpHost(), $unsigned]), Sealing::key(self::PURPOSE, $actor, $secret), true);

        return rtrim(strtr(base64_encode($mac), '+/', '-_'), '=');
    }
}
