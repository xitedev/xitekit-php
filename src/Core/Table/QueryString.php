<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/**
 * Reads a raw query string as the table URL contract does (§8.1): `&`-separated pairs in order,
 * `+` as a space, `%XX` escapes, ill-formed UTF-8 replaced by U+FFFD per maximal subpart. Never
 * PHP's `parse_str()`, which merges repeated keys, nests brackets and rewrites `.` in names.
 */
final class QueryString
{
    private function __construct() {}

    /**
     * The first `$most` pairs (empty parts not counted).
     *
     * @return list<array{string, string}>
     */
    public static function pairs(string $query, int $most = PHP_INT_MAX): array
    {
        if (str_starts_with($query, '?')) {
            $query = substr($query, 1);
        }
        $pairs = [];
        foreach (explode('&', $query) as $part) {
            if ($part === '') {
                continue;
            }
            if (count($pairs) === $most) {
                break;
            }
            [$name, $value] = str_contains($part, '=') ? explode('=', $part, 2) : [$part, ''];
            $pairs[] = [self::decode($name), self::decode($value)];
        }

        return $pairs;
    }

    public static function decode(string $text): string
    {
        $text = str_replace('+', ' ', $text);
        $decoded = (string) preg_replace_callback('/%([0-9A-Fa-f]{2})/', static fn (array $hex): string => chr(((int) hexdec($hex[1])) & 0xFF), $text);

        return self::scrub($decoded);
    }

    /** `$bytes` as UTF-8, each maximal ill-formed subpart replaced by U+FFFD. */
    public static function scrub(string $bytes): string
    {
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }
        $out = '';
        $length = strlen($bytes);
        $at = 0;
        while ($at < $length) {
            $lead = ord($bytes[$at]);
            if ($lead < 0x80) {
                $out .= $bytes[$at++];

                continue;
            }
            [$need, $low, $high] = match (true) {
                $lead >= 0xC2 && $lead <= 0xDF => [1, 0x80, 0xBF],
                $lead === 0xE0 => [2, 0xA0, 0xBF],
                $lead === 0xED => [2, 0x80, 0x9F],
                $lead >= 0xE1 && $lead <= 0xEF => [2, 0x80, 0xBF],
                $lead === 0xF0 => [3, 0x90, 0xBF],
                $lead === 0xF4 => [3, 0x80, 0x8F],
                $lead >= 0xF1 && $lead <= 0xF3 => [3, 0x80, 0xBF],
                default => [0, 0, 0],
            };
            $taken = 1;
            while ($taken <= $need && $at + $taken < $length) {
                $byte = ord($bytes[$at + $taken]);
                if ($byte < ($taken === 1 ? $low : 0x80) || $byte > ($taken === 1 ? $high : 0xBF)) {
                    break;
                }
                $taken++;
            }
            $out .= $taken === $need + 1 && $need > 0 ? substr($bytes, $at, $taken) : "\u{FFFD}";
            $at += $taken;
        }

        return $out;
    }
}
