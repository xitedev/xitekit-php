<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use stdClass;

/**
 * The checks of a served stored file (D130, D164, D214, D216, D218, D220): `file {kind}` is the
 * whole synthetic file of `docs/fixtures.md`; `file {kind, range}` on a `statusIn` step is the
 * whole file (200), the asked part (206) or, for a range past the end or reversed, a bare 416.
 */
final class Files
{
    /** Range numbers in a case have at most six digits, as `check:cases` reads them. */
    private const int MAX_DIGITS = 6;

    private function __construct() {}

    /** The kind of an expected `file`; a `file` without one breaks the case. */
    public static function kind(string $id, mixed $file): string
    {
        if (! $file instanceof stdClass || ! is_string($file->kind ?? null)) {
            throw new MalformedCase("{$id}: `file` without a kind");
        }
        foreach (array_keys(get_object_vars($file)) as $key) {
            if (! in_array($key, ['kind', 'range'], true)) {
                throw new MalformedCase("{$id}: `file.{$key}` is not a file key");
            }
        }

        return $file->kind;
    }

    /** @return list<string> the body is not the whole synthetic file of `$kind` */
    public static function wholeProblems(string $id, string $kind, Answer $answer): array
    {
        return $answer->body === Multipart::file($kind) ? [] : ["{$id}: the body is not the synthetic `{$kind}` file"];
    }

    /**
     * The range a `Range` header asks of a `$size`-byte file: `bytes=<start>-<end>` as written, a
     * suffix `bytes=-<n>` (n > 0) as the last n bytes (the whole file when n is larger), an
     * open-ended `bytes=<start>-` starting inside the file as start to the last byte; null for
     * any other header.
     *
     * @return array{int, int}|null
     */
    public static function askedRange(string $header, int $size): ?array
    {
        if (! str_starts_with($header, 'bytes=') || ! str_contains($header, '-')) {
            return null;
        }
        [$start, $end] = explode('-', substr($header, 6), 2);
        $digits = static fn (string $text): ?int => $text !== '' && strlen($text) <= self::MAX_DIGITS && ctype_digit($text) ? (int) $text : null;

        return match (true) {
            $start === '' && $end !== '' => ($n = $digits($end)) !== null && $n > 0 && $size > 0 ? [max(0, $size - $n), $size - 1] : null,
            $start !== '' && $end === '' => ($s = $digits($start)) !== null && $s < $size ? [$s, $size - 1] : null,
            $start !== '' => ($s = $digits($start)) !== null && ($e = $digits($end)) !== null ? [$s, $e] : null,
            default => null,
        };
    }

    /**
     * D214: a served range answers the whole synthetic file without `Content-Range` (200) or
     * the asked part, ended at the last byte (D218), with `Content-Range: bytes <start>-<end>/<size>`
     * (206); a stated `Content-Length` is the exact byte count.
     *
     * @param  array{int, int}  $range
     * @return list<string>
     */
    public static function rangeProblems(string $id, string $kind, array $range, Answer $answer): array
    {
        $whole = Multipart::file($kind);
        $size = strlen($whole);
        [$start, $end] = $range;
        $end = min($end, max(0, $size - 1));
        $partial = $answer->status === 206;
        $bytes = $partial ? substr($whole, $start, $end - $start + 1) : $whole;
        $want = $partial ? "bytes {$start}-{$end}/{$size}" : null;
        $joined = static fn (string $name): ?string => $answer->header($name) === [] ? null : implode(', ', $answer->header($name));
        $problems = [];
        if ($answer->body !== $bytes) {
            $problems[] = sprintf('%s: a %d to a range is not %s of the synthetic `%s` file', $id, $answer->status, $partial ? 'the asked part' : 'the whole', $kind);
        }
        $length = $joined('Content-Length');
        if ($length !== null && $length !== (string) strlen($bytes)) {
            $problems[] = sprintf('%s: Content-Length %s on a %d to a range, expected %d', $id, $length, $answer->status, strlen($bytes));
        }
        if ($joined('Content-Range') !== $want) {
            $problems[] = sprintf('%s: Content-Range %s on a %d to a range, expected %s', $id, JsonValue::show($joined('Content-Range')), $answer->status, JsonValue::show($want));
        }

        return $problems;
    }

    /**
     * D216: the 416 to a range past the end of a served file or reversed: no body, exactly
     * `Cache-Control: no-store`, `Content-Range: bytes * /<size>` and no
     * `Access-Control-Allow-Origin` when the step pins it absent.
     *
     * @return list<string>
     */
    public static function unsatisfiableProblems(string $id, stdClass $expected, int $size, Answer $answer): array
    {
        $joined = static fn (string $name): ?string => $answer->header($name) === [] ? null : implode(', ', $answer->header($name));
        $problems = [];
        if ($answer->body !== '') {
            $problems[] = "{$id}: a 416 to a range past the end or reversed has a body";
        }
        $want = "bytes */{$size}";
        if ($joined('Content-Range') !== $want) {
            $problems[] = sprintf('%s: Content-Range %s on a 416, expected "%s"', $id, JsonValue::show($joined('Content-Range')), $want);
        }
        if ($joined('Cache-Control') !== 'no-store') {
            $problems[] = sprintf('%s: Cache-Control %s on a 416, expected "no-store"', $id, JsonValue::show($joined('Cache-Control')));
        }
        $headers = ($expected->headers ?? null) instanceof stdClass ? get_object_vars($expected->headers) : [];
        $corsAbsent = array_any(array_keys($headers), static fn (string|int $name): bool => strcasecmp((string) $name, 'Access-Control-Allow-Origin') === 0 && $headers[$name] === null);
        if ($corsAbsent && $joined('Access-Control-Allow-Origin') !== null) {
            $problems[] = "{$id}: Access-Control-Allow-Origin on a 416, expected none";
        }

        return $problems;
    }
}
