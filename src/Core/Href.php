<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

use InvalidArgumentException;

/**
 * Link and target rules of `common.schema.json`: `href` (display links), `localHref`
 * (same-origin targets, D25) and `navHref` (menu links), and the encoders that build them.
 */
final class Href
{
    private const string PCHAR = 'A-Za-z0-9\-._~!$&\'()*+,;=:@';

    private function __construct() {}

    /**
     * `$defs/href`: an app-relative path (not `//` or `/\`), `?query`, `#fragment`, `http://`,
     * `https://`, `mailto:` or `tel:`; 1 to 2048 characters without control characters,
     * White_Space or U+FEFF.
     */
    public static function isHref(string $href): bool
    {
        if (Text::hasForbidden($href) || ! self::lengthOk($href)) {
            return false;
        }
        if (str_starts_with($href, '/')) {
            return ! str_starts_with($href, '//') && ! str_starts_with($href, '/\\');
        }
        foreach (['?', '#', 'http://', 'https://', 'mailto:', 'tel:'] as $prefix) {
            if (str_starts_with($href, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * `$defs/localHref` (D25): `/` plus a path of pchar or `%XX` segments (no empty, `.` or `..`
     * segment, no `%2e`, `%2f` or `%5c`), an optional trailing `/`, then any `?query` and
     * `#fragment`; no backslash, control character, White_Space or U+FEFF anywhere.
     */
    public static function isLocal(string $href): bool
    {
        if (Text::hasForbidden($href, '\\') || ! self::lengthOk($href) || ! str_starts_with($href, '/')) {
            return false;
        }
        $rest = substr($href, 1);
        $path = substr($rest, 0, strcspn($rest, '?#'));
        if ($path === '') {
            return true;
        }
        if (str_ends_with($path, '/')) {
            $path = substr($path, 0, -1);
        }
        foreach (explode('/', $path) as $segment) {
            if (! self::segmentOk($segment)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Where the `303` of an Inertia command call lands (D40): `$return` when it is a `localHref`
     * whose path is the path of the table page `$page`, else the page's path without its query.
     * Never the `Referer`.
     *
     * @throws InvalidArgumentException when `$page` is not a `localHref`
     */
    public static function landing(string $page, ?string $return): string
    {
        if (! self::isLocal($page)) {
            throw new InvalidArgumentException('a table page is a localHref');
        }
        $path = static fn (string $href): string => substr($href, 0, strcspn($href, '?#'));
        if ($return !== null && self::isLocal($return) && $path($return) === $path($page)) {
            return $return;
        }

        return $path($page);
    }

    /**
     * `$defs/navHref`: a local href, or `https://host[:port]` (labels of `[A-Za-z0-9-]`, a port
     * of 1 to 5 digits, no userinfo) plus anything without a backslash, control character,
     * White_Space or U+FEFF.
     */
    public static function isNav(string $href): bool
    {
        if (str_starts_with($href, '/')) {
            return self::isLocal($href);
        }
        if (Text::hasForbidden($href, '\\') || ! self::lengthOk($href) || ! str_starts_with($href, 'https://')) {
            return false;
        }
        $rest = substr($href, 8);
        $authority = substr($rest, 0, strcspn($rest, '/?#'));
        $colon = strpos($authority, ':');
        $host = $colon === false ? $authority : substr($authority, 0, $colon);
        $port = $colon === false ? null : substr($authority, $colon + 1);
        foreach (explode('.', $host) as $label) {
            if (preg_match('/^[A-Za-z0-9-]+$/D', $label) !== 1) {
                return false;
            }
        }

        return $port === null || preg_match('/^[0-9]{1,5}$/D', $port) === 1;
    }

    /**
     * `$href` with every path byte that is not pchar, `/`, `\` or a `%XX` escape percent-encoded,
     * and every forbidden character after the path encoded; the result is checked again by the
     * caller (a `..` segment or a `\` still fails `isLocal`).
     */
    public static function encodeLocal(string $href): string
    {
        $pathEnd = strcspn($href, '?#');
        $path = substr($href, 0, $pathEnd);
        $rest = substr($href, $pathEnd);
        $out = '';
        $length = strlen($path);
        for ($i = 0; $i < $length; $i++) {
            $byte = $path[$i];
            $escape = $byte === '%' && preg_match('/^[0-9A-Fa-f]{2}$/D', substr($path, $i + 1, 2)) === 1;
            $out .= self::isPchar($byte) || $escape || $byte === '/' || $byte === '\\'
                ? $byte
                : sprintf('%%%02X', ord($byte));
        }
        if (! Text::isUtf8($rest)) {
            return $out.self::encodeBytes($rest, static fn (string $byte): bool => ord($byte) < 0x80
                && ! Text::hasForbidden($byte, '\\'));
        }
        foreach (mb_str_split($rest, 1, 'UTF-8') as $char) {
            $out .= Text::hasForbidden($char, '\\') ? self::encodeBytes($char, static fn (): bool => false) : $char;
        }

        return $out;
    }

    /**
     * `$text` as one path segment: unreserved bytes kept, the rest `%XX`; null for an empty,
     * `.` or `..` segment, which names no record.
     */
    public static function pathSegment(string $text): ?string
    {
        if ($text === '' || $text === '.' || $text === '..') {
            return null;
        }

        return self::encodeBytes($text, static fn (string $byte): bool => preg_match('/^[A-Za-z0-9\-._~]$/D', $byte) === 1);
    }

    /** ECMAScript `encodeURIComponent` over the UTF-8 bytes of `$text`. */
    public static function encodeUriComponent(string $text): string
    {
        return self::encodeBytes($text, static fn (string $byte): bool => preg_match("/^[A-Za-z0-9\\-_.!~*'()]$/D", $byte) === 1);
    }

    /** The target `{endpoint}/{suffix}` that a client computes (D25). */
    public static function computedTarget(string $endpoint, string $suffix): string
    {
        return $endpoint.'/'.$suffix;
    }

    /** Why the computed target of `$endpoint` and `$suffix` is not a local href, if it is not. */
    public static function targetProblem(string $endpoint, string $suffix): ?string
    {
        $target = self::computedTarget($endpoint, $suffix);
        if (self::isLocal($target)) {
            return null;
        }
        $shown = Text::isUtf8($target) ? mb_substr($target, 0, 64, 'UTF-8') : substr($target, 0, 64);

        return sprintf(
            'computed target `%s` (%d characters) is not a same-origin target (D25)',
            addcslashes($shown, "\0..\37\177\\"),
            Text::length($target),
        );
    }

    private static function lengthOk(string $href): bool
    {
        $length = Text::length($href);

        return $length >= 1 && $length <= 2048;
    }

    private static function isPchar(string $byte): bool
    {
        return preg_match('/^['.self::PCHAR.']$/D', $byte) === 1;
    }

    private static function segmentOk(string $segment): bool
    {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            return false;
        }

        return preg_match('/^(?:['.self::PCHAR.']|%(?![2][eEfF]|[5][cC])[0-9A-Fa-f]{2})+$/D', $segment) === 1;
    }

    /** @param callable(string): bool $keep */
    private static function encodeBytes(string $text, callable $keep): string
    {
        $out = '';
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $out .= $keep($text[$i]) ? $text[$i] : sprintf('%%%02X', ord($text[$i]));
        }

        return $out;
    }
}
