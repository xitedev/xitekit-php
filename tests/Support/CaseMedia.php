<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\Media;
use Xite\Xitekit\Laravel\MediaRedirect;
use Xite\Xitekit\Laravel\SignedMedia;
use Xite\Xitekit\Laravel\Tables;
use Xite\Xitekit\Laravel\TemporaryOverrides;
use Xite\Xitekit\Laravel\VerifiedMedia;
use Xite\Xitekit\Testing\Cases\Multipart;
use Xite\Xitekit\Testing\Cases\ResourceCase;

/**
 * The case media endpoint (`input.media`, D130, D164): `GET`/`HEAD {media.url}` serves a stored
 * file through {@see Media::answer} only for a media whose record is inside the actor's scope
 * and an actor holding `media.see`; an unknown id, a record outside the scope, a missing ability
 * and a request without a session are the same {@see Media::notFound}. Each seeded media row is
 * stored as the synthetic file of its `kind`; an application reads the bytes from its disk.
 *
 * Controls: `unscoped`, `media-inline`, `media-no-see`, `media-json-refusal` (an unknown id
 * answered by the error page), `media-etag`, `range-skips-access`, `range-tells-size`,
 * `range-ignored` (conforms), `range-wrong-total`, `range-wrong-part`,
 * `range-whole-with-content-range`, `range-if-range-honoured`, `range-past-end-416` (conforms),
 * `range-past-end-before-access`, `range-past-end-no-size`, `range-past-end-with-body`,
 * `range-past-end-cacheable`, `range-past-end-wrong-size`, `range-past-end-cors`,
 * `range-past-end-part`, `range-tail-unclamped`, `range-multi-first-part`, `range-suffix-as-head`,
 * `head-skips-access`, `anonymous-served`, `refusal-differs` (an out-of-scope 404 with a header
 * the unknown id lacks).
 *
 * A signed case (`media.signed`, D134) verifies the URL through {@see SignedMedia} before the
 * scope and ability checks. Controls: `signed-unchecked`, `signed-long-life` (served up to 20
 * minutes), `signed-referrer`, `signed-json-refusal`, `signed-range-skips-checks`,
 * `signed-range-past-end-before-verify`, `signed-shaped-before-verify` (a suffix or open-ended
 * range served first); `signed-cacheable` and `media-see-alone` live in {@see CaseForms} (and
 * `signed-cacheable` in {@see CaseDetail}). In
 * redirect mode (`media.signed.redirect`, D143) a verified URL goes through {@see MediaRedirect}
 * to the fake storage; controls `redirect-*` (see {@see storageUrl}, {@see redirectFault}),
 * `redirect-refusals` and `signed-range-served-locally`.
 */
final readonly class CaseMedia
{
    public function __construct(private CaseApp $app, private ResourceCase $case, private ?string $control) {}

    public function register(): void
    {
        $url = str_replace('{id}', '{mediaId}', (string) $this->spec()->url);
        // `get` answers HEAD too: the same checks, the same headers, no bytes.
        Route::middleware('web')->get($url, fn (Request $request, string $mediaId): Response => $this->show($request, $mediaId));
    }

    private function spec(): stdClass
    {
        $media = $this->case->input->media ?? null;

        return $media instanceof stdClass ? $media : throw new \LogicException('the case has no `media` input');
    }

    private function show(Request $request, string $segment): Response
    {
        $spec = $this->spec();
        $range = $request->getMethod() === 'GET' && $request->headers->has('Range') ? (string) $request->headers->get('Range') : null;
        // Only the canonical form of an id: `01` and `+1` are unknown ids, not media 1.
        $id = ctype_digit($segment) && (string) (int) $segment === $segment ? (int) $segment : 0;
        $row = DB::connection(CaseApp::CONNECTION)->table((string) $spec->table)->where('id', $id)->first();
        if ($row !== null && $this->control === 'range-past-end-before-access' && $range !== null && $this->pastEnd($range, $row)) {
            return $this->unsatisfiable($row);
        }
        $signed = isset($spec->signed) ? self::signer($spec) : null;
        $verified = null;
        if ($signed !== null) {
            $early = $this->beforeVerify($request, $row, $range);
            if ($early !== null) {
                return $early;
            }
            $unchecked = $this->control === 'signed-unchecked' || ($this->control === 'signed-range-skips-checks' && $range !== null);
            $verified = $unchecked ? new VerifiedMedia(PHP_INT_MAX) : $signed->verified($request) ?? $this->longLife(static fn (): ?VerifiedMedia => $signed->verified($request));
            if ($verified === null) {
                if ($this->control === 'signed-json-refusal') {
                    abort(404);
                }

                return Media::notFound();
            }
        }
        $actor = $this->app->actorOf($request);
        $see = $this->control === 'media-no-see' || ($actor !== null && in_array($spec->see ?? null, $actor->abilities, true));
        $reached = $row !== null && $actor !== null && $see && $this->app->scoped($this->case->input, $actor)
            ->where((string) $this->case->input->resource->key, $row->{(string) $spec->foreignKey})->exists();
        $skips = $row !== null && (($this->control === 'range-skips-access' && $range !== null)
            || ($this->control === 'head-skips-access' && $request->getMethod() === 'HEAD')
            || ($this->control === 'anonymous-served' && $actor === null));
        if (! $reached && ! $skips) {
            if ($this->control === 'media-json-refusal' && $row === null) {
                abort(404);
            }
            // Control: a refusal that still goes to the storage (D143 item 6).
            if ($this->control === 'redirect-refusals' && $row !== null && ($spec->signed->redirect ?? null) instanceof stdClass) {
                return new Response('', 302, ['Location' => $this->storageUrl($spec->signed->redirect, $row, Date::now()->getTimestamp() + 30, new TemporaryOverrides(null, (string) $row->mime), $request)]);
            }
            $refusal = Media::notFound();
            if ($this->control === 'refusal-differs' && $row !== null) {
                $refusal->headers->set('X-Media-Owner', 'other');
            }
            if ($this->control === 'range-tells-size' && $range !== null && $row !== null) {
                $refusal->headers->set('Content-Range', 'bytes */'.strlen(self::bytes($row)));
            }

            return $refusal;
        }
        assert($row instanceof stdClass);
        if ($range !== null && $this->pastEnd($range, $row) && str_starts_with((string) $this->control, 'range-past-end') && $this->control !== 'range-past-end-part') {
            return $this->unsatisfiable($row);
        }
        $redirect = $spec->signed->redirect ?? null;
        if ($verified !== null && $redirect instanceof stdClass && ! ($this->control === 'signed-range-served-locally' && $range !== null)) {
            $maxSeconds = is_int($redirect->maxSeconds ?? null) ? $redirect->maxSeconds : 1;
            try {
                $moved = MediaRedirect::seconds($maxSeconds)->answer($request, $verified, (string) $row->mime, (string) $row->name,
                    fn (int $expires, TemporaryOverrides $overrides): string => $this->storageUrl($redirect, $row, $expires, $overrides, $request));
            } catch (RuntimeException) {
                // After the access decision every failure is the same refusal (D143 item 6).
                return Media::notFound();
            }
            if ($moved !== null) {
                return $this->redirectFault($moved, $request);
            }
        }
        $answer = $verified !== null
            ? SignedMedia::file($this->served($request), $verified, self::bytes($row), (string) $row->mime, (string) $row->name)
            : Media::answer($this->served($request), self::bytes($row), (string) $row->mime, (string) $row->name);
        if ($this->control === 'signed-referrer') {
            $answer->headers->remove('Referrer-Policy');
        }

        return $this->faulted($answer, $range, $row);
    }

    /**
     * The signer of a signed case (`media.signed.ttlMinutes`, clamped to 15 minutes).
     */
    public static function signer(stdClass $media): SignedMedia
    {
        $minutes = $media->signed->ttlMinutes ?? null;

        return SignedMedia::minutes(is_int($minutes) ? $minutes : 1);
    }

    /**
     * The fake storage's presigned `GET` of a media row: `{origin}/{table}/{id}/{name}` with the
     * expiry, the overrides and a fixed signature, as an S3 presigned URL is shaped. Controls:
     * `redirect-long-life` (a minute from now whatever the signed URL has left),
     * `redirect-other-file`, `redirect-no-disposition`, `redirect-grant-to-storage` (the request's
     * query forwarded, which the library refuses).
     */
    private function storageUrl(stdClass $redirect, stdClass $row, int $expires, TemporaryOverrides $overrides, Request $request): string
    {
        $text = static fn (string $key): string => is_string($redirect->{$key} ?? null) ? $redirect->{$key} : '';
        if ($this->control === 'redirect-long-life') {
            $expires = Date::now()->getTimestamp() + 60;
        }
        $id = (int) $row->id + ($this->control === 'redirect-other-file' ? 1 : 0);
        $url = sprintf('%s/%s/%d/%s?%s=%d', $text('origin'), (string) $this->spec()->table, $id, rawurlencode((string) $row->name), rawurlencode($text('expiresParam')), $expires);
        if ($overrides->contentDisposition !== null && $this->control !== 'redirect-no-disposition') {
            $url .= '&'.rawurlencode($text('dispositionParam')).'='.rawurlencode($overrides->contentDisposition);
        }
        $url .= '&response-content-type='.rawurlencode($overrides->contentType).'&response-cache-control='.rawurlencode($overrides->cacheControl).'&signature=fake';
        if ($this->control === 'redirect-grant-to-storage' && Tables::raw($request) !== '') {
            $url .= '&'.Tables::raw($request);
        }

        return $url;
    }

    /** `redirect-cacheable` drops the `no-store`; `redirect-forwards-grant` appends the request's query to the `Location`. */
    private function redirectFault(Response $moved, Request $request): Response
    {
        if ($this->control === 'redirect-cacheable') {
            $moved->headers->remove('Cache-Control');
        }
        if ($this->control === 'redirect-forwards-grant') {
            $moved->headers->set('Location', $moved->headers->get('Location').'&'.Tables::raw($request));
        }

        return $moved;
    }

    /** The range controls that answer a signed URL before it is verified (D217, D221). */
    private function beforeVerify(Request $request, ?stdClass $row, ?string $range): ?Response
    {
        if ($row === null || $range === null) {
            return null;
        }
        if ($this->control === 'signed-range-past-end-before-verify' && $this->pastEnd($range, $row)) {
            return $this->unsatisfiable($row);
        }
        $shaped = str_starts_with($range, 'bytes=-') || str_ends_with($range, '-');
        if ($this->control === 'signed-shaped-before-verify' && $shaped) {
            return SignedMedia::file($request, new VerifiedMedia(PHP_INT_MAX), self::bytes($row), (string) $row->mime, (string) $row->name);
        }

        return null;
    }

    /**
     * Under `signed-long-life`, a second verification five minutes back: a URL is served up to
     * 20 minutes after issue, as by a signer that skipped the 15-minute clamp (D171).
     *
     * @param  callable(): ?VerifiedMedia  $verify
     */
    private function longLife(callable $verify): ?VerifiedMedia
    {
        if ($this->control !== 'signed-long-life') {
            return null;
        }
        $now = Date::now();
        Date::setTestNow($now->copy()->subSeconds(300));
        try {
            // The proof outlives the real clock as the URL does.
            return $verify() !== null ? new VerifiedMedia(PHP_INT_MAX) : null;
        } finally {
            Date::setTestNow($now);
        }
    }

    /** The request the library reads, as the range controls change it. */
    private function served(Request $request): Request
    {
        $served = $request->duplicate();
        if ($this->control === 'range-ignored') {
            $served->headers->remove('Range');
        }
        if ($this->control === 'range-if-range-honoured') {
            $served->headers->remove('If-Range');
        }

        return $served;
    }

    private function faulted(Response $answer, ?string $range, stdClass $row): Response
    {
        $size = strlen(self::bytes($row));
        match ($this->control) {
            'media-inline' => $answer->headers->remove('Content-Disposition'),
            'media-etag', 'range-if-range-honoured' => $answer->headers->set('ETag', '"xk-synthetic"'),
            'range-wrong-total' => $answer->getStatusCode() === 206
                ? $answer->headers->set('Content-Range', (string) preg_replace('~/\d+$~', '/'.($size + 1), (string) $answer->headers->get('Content-Range')))
                : null,
            'range-wrong-part' => $answer->getStatusCode() === 206 ? $answer->setContent(strrev((string) $answer->getContent())) : null,
            'range-past-end-part' => $range !== null && $this->pastEnd($range, $row) ? self::part($answer, self::bytes($row), 0, 9) : null,
            'range-tail-unclamped' => $answer->getStatusCode() === 206 && preg_match('/^bytes=(\d+)-(\d+)$/D', (string) $range, $m) === 1 && (int) $m[2] >= $size
                ? $answer->headers->set('Content-Range', "bytes {$m[1]}-{$m[2]}/{$size}")
                : null,
            'range-multi-first-part' => $range !== null && str_contains($range, ',') ? self::part($answer, self::bytes($row), 0, 1) : null,
            'range-suffix-as-head' => $range !== null && str_starts_with($range, 'bytes=-') ? self::part($answer, self::bytes($row), 0, 9) : null,
            'range-whole-with-content-range' => $range !== null && $answer->getStatusCode() === 200
                ? $answer->headers->set('Content-Range', 'bytes 0-'.($size - 1)."/{$size}")
                : null,
            default => null,
        };

        return $answer;
    }

    /** `$answer` turned into the 206 of bytes `$start`-`$end`, whatever was asked. */
    private static function part(Response $answer, string $whole, int $start, int $end): void
    {
        $size = strlen($whole);
        $answer->setStatusCode(206);
        $answer->setContent(substr($whole, $start, $end - $start + 1));
        $answer->headers->set('Content-Length', (string) ($end - $start + 1));
        $answer->headers->set('Content-Range', "bytes {$start}-{$end}/{$size}");
    }

    /** Whether `$range` starts past the end of the stored file or is reversed (D216, D218). */
    private function pastEnd(string $range, stdClass $row): bool
    {
        if (preg_match('/^bytes=(\d+)-(\d*)$/D', $range, $match) !== 1) {
            return false;
        }

        return (int) $match[1] >= strlen(self::bytes($row)) || ($match[2] !== '' && (int) $match[2] < (int) $match[1]);
    }

    /** The 416 a range layer may answer (D216), with the `range-past-end-*` faults. */
    private function unsatisfiable(stdClass $row): Response
    {
        $answer = new Response($this->control === 'range-past-end-with-body' ? 'nope' : '', 416);
        $answer->headers->remove('Content-Type');
        $size = strlen(self::bytes($row)) + ($this->control === 'range-past-end-wrong-size' ? 1 : 0);
        if ($this->control !== 'range-past-end-no-size') {
            $answer->headers->set('Content-Range', "bytes */{$size}");
        }
        if ($this->control === 'range-past-end-cors') {
            $answer->headers->set('Access-Control-Allow-Origin', '*');
        }
        if ($this->control === 'range-past-end-cacheable') {
            return $answer;
        }

        return ExactHeaderBag::cacheControl($answer, 'no-store');
    }

    private static function bytes(stdClass $row): string
    {
        return Multipart::file((string) $row->kind);
    }
}
