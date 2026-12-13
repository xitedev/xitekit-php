<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\Form\Upload;
use Xite\Xitekit\Laravel\Http\BareRefusal;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\Http\MediaFile;

/**
 * Serving stored files (D130, D164): one checked endpoint outside `/_xk/` answers a media only
 * when the session is valid, its record is inside the actor's scope and the actor may see the
 * field or block that shows it, on every `GET` and `HEAD`. An unknown id, a record outside the
 * scope and a missing ability are the same bare `404` ({@see notFound}), so ids are no oracle;
 * {@see answer} then sends the bytes with the headers that keep a file from running or
 * rendering as a page of the app.
 *
 * Keep the route out of every CORS path (`config/cors.php` `paths`), out of the static paths
 * of `SecurityHeaders` and away from ETag or `304` middleware. Answer every failure after the
 * access decision too (an unparsable id, a file missing on the disk, a storage error) with
 * {@see notFound}, never an exception, whose error page would tell "exists and in reach" apart.
 * Keep it off `auth` and `verified` middleware: a guest gets the same {@see notFound} from the
 * handler, not a redirect to the sign-in page. The bytes are held whole in memory.
 */
final class Media
{
    /** The types served inline (raster images); every other type is an attachment (D130 item 2). */
    public const array INLINE_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif'];

    private const int MAX_NAME = 255;

    private function __construct() {}

    /**
     * The answer to a media request whose access was decided: `$bytes` as stored with
     * `Content-Type` exactly `$mime` (the type detected at upload, never the client's),
     * `X-Content-Type-Options: nosniff`, `Content-Security-Policy: sandbox; default-src 'none'`,
     * `Cross-Origin-Resource-Policy: same-origin`, `Cache-Control` exactly `no-store` and, for
     * anything but {@see INLINE_TYPES}, `Content-Disposition: attachment`.
     *
     * A `GET` with one satisfiable `Range` (`bytes=<start>-<end>`, an end past the file ending at
     * its last byte, D218; open-ended `bytes=<start>-`; suffix `bytes=-<n>`, D220) answers `206`
     * with that part and `Content-Range: bytes <start>-<end>/<size>` (D214). Any other `Range`
     * (several ranges, reversed, a start past the file) and any `Range` with `If-Range` (no
     * validator is ever sent) get the whole file, `200`, which `Range` permits. A `HEAD` sends the
     * same headers without the bytes.
     *
     * @throws InvalidArgumentException when `$mime` is not a lowercase `type/subtype` (D69 stores no
     *                                  other): a broken record, reachable only by an actor who may see it
     */
    public static function answer(Request $request, string $bytes, string $mime, string $name): Response
    {
        if (! Upload::isMime($mime)) {
            throw new InvalidArgumentException('Media::answer: the stored type is not a lowercase type/subtype');
        }
        // Exactly one `Range` line: several are several ranges, answered whole.
        $ranges = $request->headers->all('Range');
        $range = $request->getMethod() === 'GET' && ! $request->headers->has('If-Range') && count($ranges) === 1
            ? self::singleRange((string) $ranges[0], strlen($bytes))
            : null;
        $size = strlen($bytes);
        $response = $range === null
            ? new MediaFile($bytes, 200, $mime)
            : new MediaFile(substr($bytes, $range[0], $range[1] - $range[0] + 1), 206, $mime);
        if ($range !== null) {
            $response->headers->set('Content-Range', "bytes {$range[0]}-{$range[1]}/{$size}");
        }
        // Stated, so a `HEAD` sends the same headers as the `GET`.
        $response->headers->set('Content-Length', (string) strlen((string) $response->getContent()));
        Untrusted::file($response);
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');
        if (! in_array($mime, self::INLINE_TYPES, true)) {
            $response->headers->set('Content-Disposition', self::contentDisposition($name));
        }

        return ExactHeaderBag::cacheControl($response, 'no-store');
    }

    /**
     * The refusal of a media request (D130 item 1, D176): a bare `404`, the same for an unknown
     * id, a record outside the actor's scope, a missing ability and a request without a session;
     * no body, no type, no `Content-Range`, `Cache-Control` exactly `no-store`.
     */
    public static function notFound(): Response
    {
        $response = new BareRefusal(404);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');

        return $response;
    }

    /**
     * One range of ASCII digits inside a file of `$size` bytes: `bytes=<start>-<end>`, an
     * open-ended `bytes=<start>-` or a suffix `bytes=-<n>`; null for any other value.
     *
     * @return array{int, int}|null
     */
    public static function singleRange(string $range, int $size): ?array
    {
        if (! str_starts_with($range, 'bytes=') || ! str_contains($range, '-')) {
            return null;
        }
        [$start, $end] = explode('-', substr($range, 6), 2);
        $digits = static function (string $text): ?int {
            if ($text === '' || ! ctype_digit($text)) {
                return null;
            }

            // Past 18 digits is past every file: as large as an integer goes.
            return strlen(ltrim($text, '0')) > 18 ? PHP_INT_MAX : (int) $text;
        };
        if ($start === '') {
            $suffix = $digits($end);

            return $suffix !== null && $suffix > 0 && $size > 0 ? [max(0, $size - $suffix), $size - 1] : null;
        }
        $first = $digits($start);
        if ($first === null) {
            return null;
        }
        if ($end === '') {
            return $first < $size ? [$first, $size - 1] : null;
        }
        $last = $digits($end);

        return $last !== null && $first <= $last && $first < $size ? [$first, min($last, $size - 1)] : null;
    }

    /**
     * `attachment; filename="<name>"` for a stored base name (D130 item 2): control, bidirectional
     * and invisible format characters dropped, `"` and `\` replaced by `_`, non-ASCII characters
     * replaced by `_` in `filename` and carried only in an added `filename*=UTF-8''<percent-encoded>`;
     * cut to 255 characters, `file` when empty. Nothing from the name ends the header value or
     * adds a parameter.
     */
    public static function contentDisposition(string $name): string
    {
        $name = mb_scrub($name, 'UTF-8');
        $kept = (string) preg_replace('/[\p{Cc}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $name);
        $kept = mb_substr($kept, 0, self::MAX_NAME, 'UTF-8');
        if ($kept === '') {
            $kept = 'file';
        }
        $ascii = (string) preg_replace('/[^\x20-\x7E]/u', '_', str_replace(['"', '\\'], '_', $kept));
        if (preg_match('/^[\x20-\x7E]*$/D', $kept) === 1) {
            return "attachment; filename=\"{$ascii}\"";
        }
        $encoded = (string) preg_replace_callback('/[^A-Za-z0-9!#$&+\-.^_`|~]/', static fn (array $byte): string => sprintf('%%%02X', ord($byte[0])), $kept);

        return "attachment; filename=\"{$ascii}\"; filename*=UTF-8''{$encoded}";
    }
}
