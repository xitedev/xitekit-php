<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Lint;

use stdClass;

/**
 * Read helpers over a decoded JSON value (objects as `stdClass`, arrays as lists), with the
 * JavaScript reading of the spec's checker: a missing member and `null` differ, and set
 * membership compares JSON values (`1` and `"1"` are two ids).
 *
 * @internal
 */
final class Json
{
    public const string MISSING = "\0missing";

    private function __construct() {}

    /** @phpstan-assert-if-true stdClass $value */
    public static function isObject(mixed $value): bool
    {
        return $value instanceof stdClass;
    }

    /** @phpstan-assert-if-true list<mixed> $value */
    public static function isList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value);
    }

    /** @return list<mixed> */
    public static function list(mixed $value): array
    {
        return self::isList($value) ? $value : [];
    }

    /** @return array<string, mixed> */
    public static function members(mixed $value): array
    {
        if (! $value instanceof stdClass) {
            return [];
        }
        $members = [];
        foreach (get_object_vars($value) as $key => $member) {
            $members[(string) $key] = $member;
        }

        return $members;
    }

    public static function has(mixed $value, string $key): bool
    {
        return $value instanceof stdClass && property_exists($value, $key);
    }

    /** The member `$key` of `$value`; null when `$value` is no object or has no such member. */
    public static function at(mixed $value, string $key): mixed
    {
        return $value instanceof stdClass && property_exists($value, $key) ? $value->{$key} : null;
    }

    /** `$value->$key` or `MISSING`, for `=== undefined` checks. */
    public static function get(mixed $value, string $key): mixed
    {
        return $value instanceof stdClass && property_exists($value, $key) ? $value->{$key} : self::MISSING;
    }

    /** A set key for a JSON value, as a JavaScript `Set` tells values apart. */
    public static function id(mixed $value): string
    {
        if ($value === self::MISSING) {
            return self::MISSING;
        }

        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE) ?: '';
    }

    /** JavaScript `String(value)` for a key (integer or string). */
    public static function text(mixed $value): string
    {
        return match (true) {
            $value === self::MISSING => 'undefined',
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value), is_string($value) => (string) $value,
            default => '[object]',
        };
    }

    /** `JSON.stringify(value)` for messages. */
    public static function show(mixed $value): string
    {
        return $value === self::MISSING ? 'undefined' : self::id($value);
    }

    /** @phpstan-assert-if-true int|float $value */
    public static function isNumber(mixed $value): bool
    {
        return is_int($value) || is_float($value);
    }
}
