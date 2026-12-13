<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

use InvalidArgumentException;

/**
 * Argument checks for the builders: each returns its argument or throws
 * `InvalidArgumentException` naming the rule.
 *
 * @internal
 */
final class Check
{
    private function __construct() {}

    public static function name(string $name, string $what = 'name'): string
    {
        return Validate::name($name) ? $name : throw new InvalidArgumentException("{$what} `{$name}` is not a name (`^[A-Za-z_][A-Za-z0-9_]*$`)");
    }

    public static function path(string $path, string $what = 'key'): string
    {
        return Validate::path($path) ? $path : throw new InvalidArgumentException("{$what} `{$path}` is not a name or dotted path");
    }

    public static function identifier(string $id, string $what = 'id'): string
    {
        return Validate::identifier($id) ? $id : throw new InvalidArgumentException("{$what} `{$id}` is not an identifier (`^[a-z0-9][a-z0-9_.-]*$`)");
    }

    public static function endpoint(string $endpoint): string
    {
        return Validate::endpoint($endpoint) ? $endpoint : throw new InvalidArgumentException("endpoint `{$endpoint}` is not a plain path");
    }

    public static function title(string $title, string $what = 'title'): string
    {
        return Validate::title($title) ? $title : throw new InvalidArgumentException("{$what} is 1 to 4000 characters of UTF-8 text");
    }

    public static function plainText(string $text, string $what = 'text'): string
    {
        return Validate::plainText($text) ? $text : throw new InvalidArgumentException("{$what} is at most 4000 characters of UTF-8 text");
    }

    /** Plain text of 1 to `$max` characters (at most `MAX_PLAIN_TEXT`). */
    public static function text(string $text, int $max, string $what): string
    {
        $max = min($max, Validate::MAX_PLAIN_TEXT);

        return Text::isUtf8($text) && Text::length($text) >= 1 && Text::length($text) <= $max
            ? $text
            : throw new InvalidArgumentException("{$what} is 1 to {$max} characters of UTF-8 text");
    }

    /** `$defs/instant`; a date-time object is converted to UTC. */
    public static function instant(string|\DateTimeInterface $instant, string $what = 'instant'): string
    {
        if ($instant instanceof \DateTimeInterface) {
            $instant = \DateTimeImmutable::createFromInterface($instant)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
        }

        return Validate::instant($instant) ? $instant : throw new InvalidArgumentException("{$what} `{$instant}` is not a UTC instant (YYYY-MM-DDTHH:MM:SSZ)");
    }

    public static function icon(string $icon): string
    {
        return Validate::icon($icon) ? $icon : throw new InvalidArgumentException("icon `{$icon}` is not an icon token");
    }

    public static function color(string $color): string
    {
        return Validate::colorToken($color) ? $color : throw new InvalidArgumentException("color `{$color}` is not a color token");
    }

    public static function cssClass(string $class): string
    {
        return Validate::cssClass($class) ? $class : throw new InvalidArgumentException('a CSS class has no < > " \' or ` and at most 512 characters');
    }

    public static function localHref(string $href): string
    {
        return Href::isLocal($href) ? $href : throw new InvalidArgumentException("`{$href}` is not a same-origin path (localHref, D25)");
    }

    public static function between(int $value, int $min, int $max, string $what): int
    {
        return $value >= $min && $value <= $max ? $value : throw new InvalidArgumentException("{$what} {$value} is not {$min} to {$max}");
    }

    /** A filter or option value: a string, a boolean or a safe integer. */
    public static function scalar(mixed $value, string $what = 'value'): string|bool|int
    {
        return match (true) {
            is_string($value) && Text::isUtf8($value), is_bool($value) => $value,
            is_int($value) && Number::isSafe($value) => $value,
            default => throw new InvalidArgumentException("{$what} is a UTF-8 string, a boolean or a safe integer"),
        };
    }

    /**
     * @param  iterable<string>  $names
     * @return list<string>
     */
    public static function uniqueNames(iterable $names, string $what, bool $paths = false): array
    {
        $out = [];
        foreach ($names as $name) {
            $paths ? self::path($name, $what) : self::name($name, $what);
            if (in_array($name, $out, true)) {
                throw new InvalidArgumentException("{$what} `{$name}` is listed twice");
            }
            $out[] = $name;
        }

        return $out;
    }
}
