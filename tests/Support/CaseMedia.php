<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\Media;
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
        $answer = Media::answer($this->served($request), self::bytes($row), (string) $row->mime, (string) $row->name);

        return $this->faulted($answer, $range, $row);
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
