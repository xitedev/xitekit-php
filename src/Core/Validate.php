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

    /** `YYYY-MM-DD` of a real day (`format: date`), year 1 to 9999. */
    public static function date(string $text): bool
    {
        if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $text, $parts) !== 1) {
            return false;
        }
        [, $year, $month, $day] = array_map(intval(...), $parts);

        return $year >= 1 && checkdate($month, $day, $year);
    }

    /** `$defs/instant`: a real UTC instant `YYYY-MM-DDTHH:MM:SSZ`. */
    public static function instant(string $text): bool
    {
        if (preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})Z$/D', $text, $parts) !== 1) {
            return false;
        }

        return self::date($parts[1]) && (int) $parts[2] <= 23 && (int) $parts[3] <= 59 && (int) $parts[4] <= 59;
    }

    /** `$defs/locale`: `^[a-z]{2,3}(-[A-Z]{2})?$`. */
    public static function locale(string $locale): bool
    {
        return preg_match('/^[a-z]{2,3}(-[A-Z]{2})?$/D', $locale) === 1;
    }

    /** `form.schema.json#/$defs/lockVersion`: 1 to 128 characters of `[A-Za-z0-9._~-]`. */
    public static function lockVersion(string $version): bool
    {
        return preg_match('/^[A-Za-z0-9._~-]{1,128}$/D', $version) === 1;
    }

    /** An error-bag key (`validation-error.schema.json#/$defs/errors`): dotted, never brackets. */
    public static function errorKey(string $key): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_-]*(\.([A-Za-z_][A-Za-z0-9_]*|[0-9]+|[a-z]{2,3}(-[A-Z]{2})?))*$/D', $key) === 1;
    }

    private static function nameSegment(string $name): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) === 1;
    }
}
