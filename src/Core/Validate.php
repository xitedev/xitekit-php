<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

/** String shapes of `common.schema.json` that the builders check before anything is sent. */
final class Validate
{
    /** `$defs/plainText` `maxLength`. */
    public const int MAX_PLAIN_TEXT = 4000;

    private function __construct() {}

    /** `$defs/endpoint`: `/` plus segments of `[A-Za-z0-9._~-]`, no `.` or `..`, ≤ 2048 bytes. */
    public static function endpoint(string $path): bool
    {
        if (strlen($path) > 2048 || ! str_starts_with($path, '/')) {
            return false;
        }
        foreach (explode('/', substr($path, 1)) as $segment) {
            if ($segment === '.' || $segment === '..' || preg_match('/^[A-Za-z0-9._~-]+$/D', $segment) !== 1) {
                return false;
            }
        }

        return true;
    }

    /** `$defs/name`: `^[A-Za-z_][A-Za-z0-9_]*$`, ≤ 128. */
    public static function name(string $name): bool
    {
        return strlen($name) <= 128 && self::nameSegment($name);
    }

    /** `$defs/identifier`: `^[a-z0-9][a-z0-9_.-]*$`, ≤ 191. */
    public static function identifier(string $id): bool
    {
        return strlen($id) <= 191 && preg_match('/^[a-z0-9][a-z0-9_.-]*$/D', $id) === 1;
    }

    /** `$defs/path`: dot-separated names, ≤ 255. */
    public static function path(string $path): bool
    {
        if (strlen($path) > 255) {
            return false;
        }
        foreach (explode('.', $path) as $segment) {
            if (! self::nameSegment($segment)) {
                return false;
            }
        }

        return true;
    }

    /** A `sort=` value: comma-separated `-?[A-Za-z_][A-Za-z0-9_.]*` keys. */
    public static function sortExpression(string $sort): bool
    {
        foreach (explode(',', $sort) as $key) {
            if (preg_match('/^-?[A-Za-z_][A-Za-z0-9_.]*$/D', $key) !== 1) {
                return false;
            }
        }

        return true;
    }

    /** `$defs/commandKey`: `^[a-z][a-zA-Z0-9_-]*$`, ≤ 64. */
    public static function commandKey(string $key): bool
    {
        return strlen($key) <= 64 && preg_match('/^[a-z][a-zA-Z0-9_-]*$/D', $key) === 1;
    }

    /** `$defs/cssClass`: no `<`, `>`, `"`, `'` or backtick, ≤ 512 characters. */
    public static function cssClass(string $class): bool
    {
        return Text::isUtf8($class) && Text::length($class) <= 512 && strpbrk($class, '<>"\'`') === false;
    }

    /** `$defs/attrName`: `^[A-Za-z][A-Za-z0-9_:-]*$`, not `on*` and not `style`. */
    public static function attrName(string $name): bool
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9_:-]*$/D', $name) === 1
            && strncasecmp($name, 'on', 2) !== 0
            && strcasecmp($name, 'style') !== 0;
    }

    /** `$defs/color`: `^[a-z][a-z0-9-]*$`, ≤ 32. */
    public static function colorToken(string $color): bool
    {
        return strlen($color) <= 32 && preg_match('/^[a-z][a-z0-9-]*$/D', $color) === 1;
    }

    /** `$defs/icon`: `^[a-z0-9]+([:-][a-z0-9]+)*$`, ≤ 128. */
    public static function icon(string $icon): bool
    {
        return strlen($icon) <= 128 && preg_match('/^[a-z0-9]+([:-][a-z0-9]+)*$/D', $icon) === 1;
    }

    /** `$defs/plainText`: UTF-8, at most 4000 characters. */
    public static function plainText(string $text): bool
    {
        return Text::isUtf8($text) && Text::length($text) <= self::MAX_PLAIN_TEXT;
    }

    /** `$defs/plainText` for a title: 1 to 4000 characters. */
    public static function title(string $text): bool
    {
        return $text !== '' && Text::isUtf8($text) && Text::length($text) <= self::MAX_PLAIN_TEXT;
    }

    /** `$defs/componentName`: `^[A-Z][A-Za-z0-9]*$`, ≤ 128. */
    public static function componentName(string $name): bool
    {
        return strlen($name) <= 128 && preg_match('/^[A-Z][A-Za-z0-9]*$/D', $name) === 1;
    }

    /** `$defs/parentHandle` (D73): 22 to 256 characters of `[A-Za-z0-9._~-]`. */
    public static function parentHandle(string $handle): bool
    {
        return preg_match('/^[A-Za-z0-9._~-]{22,256}$/D', $handle) === 1;
    }

    private static function nameSegment(string $name): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) === 1;
    }
}
