<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use stdClass;

/**
 * The `leaks` scan of the spec's `docs/fixtures.md`: no needle (a marker of a record the actor
 * must not see) anywhere in an answer, its body and every header, as sent and decoded.
 */
final class Leaks
{
    /** Bytes the embedded-JSON scan may step over per byte of text, and in all on top. */
    private const int BUDGET_PER_BYTE = 64;

    private const int BUDGET_BASE = 4_000_000;

    /** What an embedded-JSON scan that ran out of budget yields: it fails the scan. */
    private const string UNSCANNED = "\0xitekit: the text is too deeply bracketed to scan for leaks\0";

    private function __construct() {}

    /**
     * What the scan finds in `$answer`: every needle as a substring of the body (without
     * `meta.ignored`) or a header, and a needle of 7 or more digits in `$digitNeedles` also by
     * any 7 consecutive of its digits inside the digits of one string of a JSON body, which
     * catches formatted forms of a number (`+1 202 555 0143`) and never a mask's 4-digit tail.
     *
     * @param  list<string>  $needles
     * @param  list<string>  $digitNeedles
     * @return list<string>
     */
    public static function problems(Answer $answer, array $needles, array $digitNeedles): array
    {
        $problems = [];
        $body = self::scannedBody(self::scrub($answer->body));
        $found = self::found($answer, $body, $needles);
        if ($found !== null) {
            $problems[] = $found;
        }
        $json = self::json($body);
        if ($json[0]) {
            $needle = self::digitLeak($json[1], $digitNeedles);
            if ($needle !== null) {
                $problems[] = "the body leaks the digits of `{$needle}` (status {$answer->status})";
            }
        }

        return $problems;
    }

    /**
     * The first needle found in `$body` (in place of the answer's own body) or a header, as
     * sent or decoded; null when none is.
     *
     * @param  list<string>  $needles
     */
    public static function found(Answer $answer, string $body, array $needles): ?string
    {
        $texts = [['the body', self::scrub($body)]];
        foreach ($answer->headers as [$name, $value]) {
            $name = strtolower($name);
            $texts[] = ["the header `{$name}`", $name.': '.self::scannedHeader($name, self::scrub($value))];
        }
        $texts = array_map(static fn (array $text): array => [$text[0], self::decoded($text[1])], $texts);
        foreach ($texts as [$place, $forms]) {
            if (in_array(self::UNSCANNED, $forms, true)) {
                return "{$place} is too deeply bracketed to scan for leaks (status {$answer->status})";
            }
        }
        foreach ($needles as $needle) {
            if ($needle === '') {
                return 'an empty needle matches every response';
            }
            foreach ($texts as [$place, $forms]) {
                if (array_any($forms, static fn (string $form): bool => str_contains($form, $needle))) {
                    return "{$place} leaks `{$needle}` (status {$answer->status})";
                }
            }
        }

        return null;
    }

    /**
     * The part of a header value the scan searches: the allowlists of a `Permissions-Policy`
     * without its feature names (`microphone=()` is not a leaked `phone`), a CSP without its
     * random `'nonce-…'` sources, any other header whole.
     */
    public static function scannedHeader(string $name, string $value): string
    {
        return match (strtolower($name)) {
            'permissions-policy' => implode(', ', array_map(
                static fn (string $entry): string => str_contains($entry, '=') ? explode('=', $entry, 2)[1] : '',
                explode(',', $value),
            )),
            'content-security-policy', 'content-security-policy-report-only' => implode(' ', array_filter(
                explode(' ', $value),
                static fn (string $token): bool => ! str_starts_with($token, "'nonce-"),
            )),
            default => $value,
        };
    }

    /**
     * `$text` as sent, and decoded as JSON strings, HTML entities and percent encoding, in every
     * order that matters for a page embedded in HTML or a URL.
     *
     * @return list<string>
     */
    public static function decoded(string $text): array
    {
        $html = self::htmlUnescape($text);
        $forms = [$text, self::percentDecode($text), self::percentDecode($html)];
        foreach ([$text, $html] as $source) {
            $strings = self::jsonStrings($source);
            if ($strings !== null) {
                $forms[] = $strings;
            }
        }
        $forms[] = $html;

        return $forms;
    }

    /**
     * The body the scan reads: a JSON body without the `ignored` list of any `meta` object (table
     * data, a page's `props.data`, a widget's data), which echoes the client's own input.
     */
    public static function scannedBody(string $text): string
    {
        [$ok, $body] = self::json($text);
        if (! $ok || ! self::stripIgnored($body)) {
            return $text;
        }

        return json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE) ?: $text;
    }

    /** Drops `ignored` from every `meta` object in `$value`; whether any was dropped. */
    public static function stripIgnored(mixed &$value): bool
    {
        $stripped = false;
        if ($value instanceof stdClass) {
            if (isset($value->meta) && $value->meta instanceof stdClass && property_exists($value->meta, 'ignored')) {
                unset($value->meta->ignored);
                $stripped = true;
            }
            foreach (get_object_vars($value) as $key => $item) {
                if (self::stripIgnored($item)) {
                    $value->{$key} = $item;
                    $stripped = true;
                }
            }
        } elseif (is_array($value)) {
            if (! array_is_list($value) && is_array($value['meta'] ?? null) && ! array_is_list($value['meta'])
                && array_key_exists('ignored', $value['meta'])) {
                unset($value['meta']['ignored']);
                $stripped = true;
            }
            foreach ($value as $index => $item) {
                if (self::stripIgnored($item)) {
                    $value[$index] = $item;
                    $stripped = true;
                }
            }
        }

        return $stripped;
    }

    /**
     * The first needle with 7 or more digits whose 7-digit run occurs in the digits of one string
     * of `$json` (keys included).
     *
     * @param  list<string>  $needles
     */
    public static function digitLeak(mixed $json, array $needles): ?string
    {
        $received = array_map(self::digits(...), self::strings($json));
        foreach ($needles as $needle) {
            $digits = self::digits($needle);
            for ($start = 0; $start + 7 <= strlen($digits); $start++) {
                $run = substr($digits, $start, 7);
                if (array_any($received, static fn (string $text): bool => str_contains($text, $run))) {
                    return $needle;
                }
            }
        }

        return null;
    }

    private static function digits(string $text): string
    {
        return (string) preg_replace('/[^0-9]+/', '', $text);
    }

    /** @return list<string> every string of `$value`, object keys included */
    private static function strings(mixed $value): array
    {
        if (is_string($value)) {
            return [$value];
        }
        $out = [];
        if ($value instanceof stdClass) {
            foreach (get_object_vars($value) as $key => $item) {
                $out[] = (string) $key;
                array_push($out, ...self::strings($item));
            }
        } elseif (is_array($value)) {
            $object = ! array_is_list($value);
            foreach ($value as $key => $item) {
                if ($object) {
                    $out[] = (string) $key;
                }
                array_push($out, ...self::strings($item));
            }
        }

        return $out;
    }

    /**
     * Whether `$text` is JSON, and its value with objects as arrays: the scan needs only strings
     * and keys, and an array (unlike `stdClass`) takes any key, `"\u0000…"` included. Invalid
     * UTF-8 reads as U+FFFD, as a lossy text read does.
     *
     * @return array{bool, mixed}
     */
    private static function json(string $text): array
    {
        $value = json_decode($text, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);

        return json_last_error() === JSON_ERROR_NONE ? [true, $value] : [false, null];
    }

    /**
     * Every string of `$text` read as JSON (keys and values), or of each JSON value embedded in
     * it from a `{` (`data-page="{..}"`), joined; null when there is none. A text whose brackets
     * would take more than the scan budget fails closed: the result then holds
     * {@see self::UNSCANNED}, which no scan passes.
     */
    private static function jsonStrings(string $text): ?string
    {
        $out = '';
        $found = false;
        $offset = 0;
        $budget = self::BUDGET_PER_BYTE * strlen($text) + self::BUDGET_BASE;
        while (($start = strpos($text, '{', $offset)) !== false) {
            $offset = $start + 1;
            $end = self::valueEnd($text, $start, $budget);
            if ($budget < 0) {
                return self::UNSCANNED;
            }
            if ($end === null) {
                continue;
            }
            [$ok, $value] = self::json(substr($text, $start, $end - $start));
            if ($ok) {
                foreach (self::strings($value) as $string) {
                    $out .= $string."\n";
                }
                $found = true;
            }
        }

        return $found ? $out : null;
    }

    /** The offset just past the object that opens at `$start`, by bracket depth outside strings. */
    private static function valueEnd(string $text, int $start, int &$budget): ?int
    {
        $depth = 0;
        $length = strlen($text);
        for ($i = $start; $i < $length; $i++) {
            if (--$budget < 0) {
                return null;
            }
            $byte = $text[$i];
            if ($byte === '"') {
                for ($i++; $i < $length && $text[$i] !== '"'; $i++) {
                    if ($text[$i] === '\\') {
                        $i++;
                    }
                }
            } elseif ($byte === '{' || $byte === '[') {
                $depth++;
            } elseif ($byte === '}' || $byte === ']') {
                $depth--;
                if ($depth === 0) {
                    return $i + 1;
                }
            }
        }

        return null;
    }

    private static function htmlUnescape(string $text): string
    {
        return (string) preg_replace_callback('/&([^&;]{0,9});/', static function (array $m): string {
            $entity = $m[1];
            $code = match (true) {
                $entity === 'quot' => 0x22,
                $entity === 'amp' => 0x26,
                $entity === 'apos' => 0x27,
                $entity === 'lt' => 0x3C,
                $entity === 'gt' => 0x3E,
                preg_match('/^#[xX]\+?([0-9A-Fa-f]{1,8})$/D', $entity, $hex) === 1 => (int) hexdec($hex[1]),
                preg_match('/^#\+?([0-9]{1,10})$/D', $entity, $dec) === 1 => (int) $dec[1],
                default => null,
            };
            if ($code === null || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF)) {
                return $m[0];
            }

            return (string) mb_chr($code, 'UTF-8');
        }, $text);
    }

    private static function percentDecode(string $text): string
    {
        $decoded = (string) preg_replace_callback(
            '/%([0-9A-Fa-f]{2})|\+/',
            static fn (array $m): string => $m[0] === '+' ? ' ' : chr((int) hexdec($m[1] ?? '0') & 0xFF),
            $text,
        );

        return self::scrub($decoded);
    }

    /**
     * `$text` with invalid UTF-8 replaced by U+FFFD, as Rust's lossy read does (`mb_scrub`
     * would write `?`). `htmlspecialchars` substitutes, its decode restores the rest exactly.
     */
    private static function scrub(string $text): string
    {
        return htmlspecialchars_decode(htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), ENT_NOQUOTES);
    }
}
