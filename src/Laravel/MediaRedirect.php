<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Xite\Xitekit\Core\Form\Upload;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;

/**
 * D143 redirect mode: after a signed URL verified ({@see SignedMedia::verified()}) and the scope
 * and ability were re-checked as for a streamed answer, a `GET` or `HEAD` answers `302` to a
 * temporary storage URL of that very file instead of streaming it. Streaming
 * ({@see SignedMedia::file()}) stays the default and suits a private file best.
 *
 * The temporary URL lives at most {@see MAX_SECONDS} and ends a second before the signed URL
 * does; it is issued per request, never cached or reused. Keep the storage on another
 * registrable domain than the app, with private objects, no app cookies, no CORS reads and no
 * cache unless it keys on the full URL after verifying the signature; list its origin in the
 * CSP's `img-src` and `media-src` only. The check here only refuses the app's own host. Never log
 * the `Location` of these answers, and never put a storage URL in a payload: payloads carry the
 * signed URL only (D143 item 1). Answer every refusal, and every `RuntimeException` of
 * {@see answer()} (the only exception it throws), with {@see Media::notFound()}, never a
 * redirect or an error page (D143 item 6).
 *
 * ```php
 * $redirect = MediaRedirect::seconds(60)->answer($request, $signed, $media->mime_type, $media->file_name,
 *     fn (int $expires, TemporaryOverrides $overrides): string => Storage::disk('s3')->temporaryUrl(
 *         $media->getPathRelativeToRoot(), Date::createFromTimestamp($expires), $overrides->s3()));
 * return $redirect ?? SignedMedia::file($request, $signed, $bytes, $media->mime_type, $media->file_name);
 * ```
 */
final readonly class MediaRedirect
{
    /** The longest lifetime of the temporary storage URL (D143 item 3). */
    public const int MAX_SECONDS = 60;

    private function __construct(private int $seconds) {}

    /** Temporary URLs that live `$seconds`, clamped to 1 to {@see MAX_SECONDS}. */
    public static function seconds(int $seconds): self
    {
        return new self(max(1, min($seconds, self::MAX_SECONDS)));
    }

    /**
     * The `302` for `$request` (a signed media request that verified as `$signed`, its record
     * and ability re-checked) to the URL `$issue` returns for the stored file of type `$mime`
     * and base name `$name`. `$issue` gets the expiry (Unix seconds: the shorter of this
     * lifetime and a second before the signed URL's own) and the {@see TemporaryOverrides} to
     * sign. The answer has no body, `Cache-Control` exactly `no-store`, `Referrer-Policy:
     * no-referrer` and no `Content-Range`; a `HEAD` gets the same `302` (D164), a `Range` too
     * (D217). Null (stream the file instead) for any other method and when the signed URL has a
     * second or less left.
     *
     * @param  callable(int, TemporaryOverrides): mixed  $issue  returns the URL string
     *
     * @throws RuntimeException when `$issue` fails (its message is dropped, as a storage error may
     *                          name the object), for a `$mime` that is no lowercase type/subtype,
     *                          and for a temporary URL that is no absolute `https` URL without
     *                          userinfo or fragment on another host than the request's, or that
     *                          repeats a value of the request's query, raw or decoded; the
     *                          message never names the URL
     */
    public function answer(Request $request, VerifiedMedia $signed, string $mime, string $name, callable $issue): ?Response
    {
        $now = Date::now()->getTimestamp();
        $expires = min($now + $this->seconds, $signed->until - 1);
        if (! in_array($request->getRealMethod(), ['GET', 'HEAD'], true) || $expires <= $now) {
            return null;
        }
        if (! Upload::isMime($mime)) {
            throw new RuntimeException('MediaRedirect: the stored type is not a lowercase type/subtype');
        }
        $overrides = new TemporaryOverrides(
            contentDisposition: in_array($mime, Media::INLINE_TYPES, true) ? null : Media::contentDisposition($name),
            contentType: $mime,
        );
        try {
            $url = $issue($expires, $overrides);
            if (! is_string($url)) {
                throw new RuntimeException('not a string');
            }
        } catch (Throwable) {
            throw new RuntimeException('MediaRedirect: the storage issued no temporary URL');
        }
        $problem = self::locationProblem($url, $request->getHost(), Tables::raw($request));
        if ($problem !== null) {
            throw new RuntimeException("MediaRedirect: the temporary URL {$problem}");
        }
        $response = new Response('', 302, ['Location' => $url, 'Referrer-Policy' => 'no-referrer']);

        return ExactHeaderBag::cacheControl($response, 'no-store');
    }

    /** Why `$url` is no temporary URL to redirect to from `$host` for a request with `$query`. */
    public static function locationProblem(string $url, string $host, string $query): ?string
    {
        if (! str_starts_with($url, 'https://')) {
            return 'is not an absolute https URL';
        }
        if (preg_match('/^[\x21-\x7E]+$/D', $url) !== 1 || strpbrk($url, '#\\') !== false) {
            return 'has a fragment or a character outside printable ASCII';
        }
        $rest = substr($url, 8);
        $authority = substr($rest, 0, strcspn($rest, '/?'));
        $target = self::hostname($authority);
        if ($target === '' || str_contains($authority, '@')) {
            return 'has no host or carries userinfo';
        }
        if ($target === self::hostname($host)) {
            return "is on the app's own host";
        }
        $decoded = rawurldecode($url);
        foreach (explode('&', $query) as $pair) {
            $value = explode('=', $pair, 2)[1] ?? '';
            if ($value !== '' && (str_contains($url, $value) || str_contains($decoded, rawurldecode($value)))) {
                return "repeats a value of the request's query";
            }
        }

        return null;
    }

    /** The host of an authority without its port and one trailing dot, lowercased (an IPv6 literal keeps its brackets). */
    private static function hostname(string $authority): string
    {
        if (str_starts_with($authority, '[') && str_contains($authority, ']')) {
            $host = substr($authority, 0, (int) strpos($authority, ']') + 1);
        } else {
            $host = explode(':', $authority, 2)[0];
        }

        return strtolower(str_ends_with($host, '.') ? substr($host, 0, -1) : $host);
    }
}
