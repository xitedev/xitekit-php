<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Lint;

use stdClass;
use Xite\Xitekit\Core\Json\CanonicalJson;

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

    /**
     * The members of an object. PHP turns numeric-string keys into integers, so callers cast
     * each key with `(string)` or use `keys()`.
     *
     * @return array<array-key, mixed>
     */
    public static function members(mixed $value): array
    {
        if (! $value instanceof stdClass) {
            return [];
        }

        return get_object_vars($value);
    }

    /** @return list<string> */
    public static function keys(mixed $value): array
    {
        return array_map(strval(...), array_keys(self::members($value)));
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

        $json = json_encode(self::jsNumbers($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json === false ? '' : $json;
    }

    /** JavaScript has one number type: `1.0` is `1` and `-0` is `0`, at every depth. */
    private static function jsNumbers(mixed $value): mixed
    {
        if (is_float($value)) {
            return is_finite($value) && floor($value) === $value && abs($value) <= 9_007_199_254_740_991 ? (int) $value : $value;
        }
        if (is_array($value)) {
            return array_map(self::jsNumbers(...), $value);
        }
        if ($value instanceof stdClass) {
            $copy = new stdClass;
            foreach (get_object_vars($value) as $key => $member) {
                $copy->{$key} = self::jsNumbers($member);
            }

            return $copy;
        }

        return $value;
    }

    /**
     * `Number.isInteger(value)`.
     *
     * @phpstan-assert-if-true int|float $value
     */
    public static function isInteger(mixed $value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value);
    }

    /** JavaScript `String(value)` for a key (integer or string). */
    public static function text(mixed $value): string
    {
        return match (true) {
            $value === self::MISSING => 'undefined',
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_float($value) => CanonicalJson::number($value),
            is_int($value), is_string($value) => (string) $value,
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
