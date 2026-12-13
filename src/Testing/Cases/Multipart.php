<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use stdClass;

/**
 * The `multipart` body of a step (D126): text `fields`, then the synthetic files of the spec's
 * `docs/fixtures.md` as `parts`, each with its declared `filename` and `mime` as written. The
 * raw body goes out as sent; because PHP parses `multipart/form-data` only for a real request,
 * the in-process runner also hands the kernel the same fields and files as PHP would have read
 * them.
 */
final readonly class Multipart
{
    /** The boundary of every multipart body: it never occurs in a synthetic file. */
    public const string BOUNDARY = 'xitekit-case-boundary-7f3a9c';

    /** The 70-byte 1×1 PNG of `docs/fixtures.md`. */
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\x0dIDATx\xdac\x64\x60\xf8\x5f\x0f\x00\x02\x87\x01\x80\xeb\x47\xba\x92\x00\x00\x00\x00IEND\xaeB\x60\x82";

    /**
     * @param  array<string, string>  $fields
     * @param  list<array{name: string, filename: string, mime: ?string, bytes: string}>  $parts
     */
    private function __construct(public string $body, public array $fields, public array $parts) {}

    public static function contentType(): string
    {
        return 'multipart/form-data; boundary='.self::BOUNDARY;
    }

    /** The body of `$multipart`; throws {@see MalformedCase} on a part the DSL does not define. */
    public static function of(mixed $multipart): self
    {
        if (! $multipart instanceof stdClass) {
            throw new MalformedCase('multipart is not an object');
        }
        $body = '';
        $fields = [];
        $declared = $multipart->fields ?? new stdClass;
        $sent = $declared instanceof stdClass ? get_object_vars($declared) : throw new MalformedCase('multipart.fields is not an object');
        // In key order, as the case schema says.
        ksort($sent, SORT_STRING);
        foreach ($sent as $name => $value) {
            $name = (string) $name;
            if (! is_string($value)) {
                throw new MalformedCase("multipart field {$name} is not a string");
            }
            self::framed($name);
            if (str_contains($value, self::BOUNDARY)) {
                throw new MalformedCase('a multipart field holds the boundary');
            }
            $body .= '--'.self::BOUNDARY."\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
            $fields[$name] = $value;
        }
        $parts = [];
        $declared = $multipart->parts ?? [];
        foreach (is_array($declared) ? $declared : throw new MalformedCase('multipart.parts is not a list') as $part) {
            if (! $part instanceof stdClass) {
                throw new MalformedCase('a multipart part is not an object');
            }
            $name = $part->name ?? null;
            $filename = $part->filename ?? null;
            $kind = $part->kind ?? null;
            $mime = $part->mime ?? null;
            $size = $part->size ?? null;
            if (! is_string($name) || ! is_string($filename) || ! is_string($kind) || ($mime !== null && ! is_string($mime)) || ($size !== null && (! is_int($size) || $size < 0))) {
                throw new MalformedCase('a multipart part without a text name, filename and kind, or with a bad mime or size');
            }
            self::framed($name);
            self::framed($filename);
            if ($mime !== null) {
                self::framed($mime);
            }
            $bytes = self::file($kind, $size);
            $body .= '--'.self::BOUNDARY."\r\nContent-Disposition: form-data; name=\"{$name}\"; filename=\"{$filename}\"\r\n";
            if ($mime !== null) {
                $body .= "Content-Type: {$mime}\r\n";
            }
            $body .= "\r\n{$bytes}\r\n";
            $parts[] = ['name' => $name, 'filename' => $filename, 'mime' => $mime, 'bytes' => $bytes];
        }
        if ($parts === [] || count($parts) > 5) {
            throw new MalformedCase('multipart holds 1 to 5 parts');
        }
        $body .= '--'.self::BOUNDARY."--\r\n";

        return new self($body, $fields, $parts);
    }

    /**
     * A synthetic file of `docs/fixtures.md`, also what a test application stores for a seeded
     * media row of that kind (D130): `text` repeats to `$size`, the others are padded (zero bytes
     * after the PNG, spaces after the markup) or cut to `$size`.
     */
    public static function file(string $kind, ?int $size = null): string
    {
        [$bytes, $pad] = match ($kind) {
            'text' => ["xitekit synthetic file\n", "\0"],
            'png' => [self::PNG, "\0"],
            'svg-script' => ["<svg xmlns=\"http://www.w3.org/2000/svg\"><script>alert(1)</script></svg>\n", ' '],
            'html' => ["<!doctype html><script>alert(1)</script>\n", ' '],
            default => throw new MalformedCase("multipart kind `{$kind}`"),
        };
        if ($size === null) {
            return $bytes;
        }
        if ($kind === 'text') {
            $bytes = str_repeat($bytes, intdiv($size, strlen($bytes)) + 1);
        }

        return strlen($bytes) >= $size ? substr($bytes, 0, $size) : str_pad($bytes, $size, $pad);
    }

    private static function framed(string $text): void
    {
        if (str_contains($text, self::BOUNDARY) || strpbrk($text, "\"\r\n") !== false) {
            throw new MalformedCase("a multipart name or value breaks the framing: {$text}");
        }
    }
}
