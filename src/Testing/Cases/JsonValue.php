<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use stdClass;

/**
 * Decoded JSON (objects as `stdClass`, arrays as lists) compared and shown as `serde_json`
 * values are: an integer is never equal to a float, object keys compare as sets.
 */
final class JsonValue
{
    private function __construct() {}

    public static function equal(mixed $a, mixed $b): bool
    {
        if ($a instanceof stdClass && $b instanceof stdClass) {
            $mine = get_object_vars($a);
            $theirs = get_object_vars($b);
            if (count($mine) !== count($theirs)) {
                return false;
            }
            foreach ($mine as $key => $value) {
                if (! array_key_exists($key, $theirs) || ! self::equal($value, $theirs[$key])) {
                    return false;
                }
            }

            return true;
        }
        if (is_array($a) && is_array($b)) {
            if (count($a) !== count($b)) {
                return false;
            }
            $b = array_values($b);
            foreach (array_values($a) as $index => $value) {
                if (! self::equal($value, $b[$index])) {
                    return false;
                }
            }

            return true;
        }

        return $a === $b;
    }

    /** Compact JSON text of `$value`, as a failure message shows it. */
    public static function show(mixed $value): string
    {
        return (string) json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );
    }

    /** A deep copy: objects are not shared with `$value`. */
    public static function copy(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $out = new stdClass;
            foreach (get_object_vars($value) as $key => $item) {
                $out->{$key} = self::copy($item);
            }

            return $out;
        }

        return is_array($value) ? array_map(self::copy(...), $value) : $value;
    }

    /**
     * Removes the value at `$pointer` (an array item becomes null, so later indexes stay); false
     * when there is none.
     */
    public static function remove(mixed &$value, string $pointer): bool
    {
        $slash = strrpos($pointer, '/');
        if ($slash === false) {
            return false;
        }
        $last = str_replace(['~1', '~0'], ['/', '~'], substr($pointer, $slash + 1));
        [$found, $parent] = Pointer::get($value, substr($pointer, 0, $slash));
        if (! $found) {
            return false;
        }
        if ($parent instanceof stdClass) {
            if (! property_exists($parent, $last)) {
                return false;
            }
            unset($parent->{$last});

            return true;
        }
        if (is_array($parent) && preg_match('/^[0-9]+$/D', $last) === 1 && (int) $last < count($parent)) {
            return self::nullAt($value, substr($pointer, 0, $slash), (int) $last);
        }

        return false;
    }

    /** Sets item `$index` of the list at `$pointer` to null (lists are values, so walk to it). */
    private static function nullAt(mixed &$value, string $pointer, int $index): bool
    {
        if ($pointer === '') {
            if (! is_array($value)) {
                return false;
            }
            $value[$index] = null;

            return true;
        }
        $slash = strpos($pointer, '/', 1);
        $head = str_replace(['~1', '~0'], ['/', '~'], substr($pointer, 1, $slash === false ? null : $slash - 1));
        $rest = $slash === false ? '' : substr($pointer, $slash);
        if ($value instanceof stdClass) {
            $child = $value->{$head};
            $done = self::nullAt($child, $rest, $index);
            $value->{$head} = $child;

            return $done;
        }
        if (is_array($value)) {
            $child = $value[(int) $head];
            $done = self::nullAt($child, $rest, $index);
            $value[(int) $head] = $child;

            return $done;
        }

        return false;
    }
}
