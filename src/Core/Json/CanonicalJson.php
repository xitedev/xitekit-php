<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Json;

use JsonException;
use JsonSerializable;
use stdClass;

/**
 * The spec's canonical JSON (`docs/canonical-json.md`): two-space indent, object keys sorted
 * by UTF-16 code units at every depth, arrays in their order, numbers as ECMAScript
 * `JSON.stringify` writes them, strings escaped like it, one trailing newline.
 *
 * Lists (`array_is_list`) are JSON arrays; other arrays, `stdClass` and `JsonSerializable`
 * results that are not lists are objects. An empty PHP array is `[]`: pass `new stdClass` for
 * an empty object.
 */
final class CanonicalJson
{
    private const int FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR;

    private function __construct() {}

    /**
     * The canonical bytes of `$value`, with the trailing newline.
     *
     * @throws JsonException for a non-finite number, ill-formed UTF-8 or a value JSON has no
     *                       form for
     */
    public static function encode(mixed $value): string
    {
        return self::write($value, '')."\n";
    }

    /**
     * `$value` decoded with objects kept as `stdClass`, so `{}` and `[]` stay apart.
     *
     * @throws JsonException
     */
    public static function decode(string $json): mixed
    {
        return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
    }

    /** Compares two keys by UTF-16 code units (`Object.keys(obj).sort()`). */
    public static function compareKeys(string $a, string $b): int
    {
        return strcmp(self::utf16($a), self::utf16($b));
    }

    /**
     * A JSON number token for `$number`, as ECMAScript `Number.prototype.toString` writes it.
     * Integers are written exactly, also beyond 2^53: wire payloads go through
     * `Number::checkJson` first, which refuses them.
     *
     * @throws JsonException for NAN and INF
     */
    public static function number(int|float $number): string
    {
        if (is_int($number)) {
            return (string) $number;
        }
        if (! is_finite($number)) {
            throw new JsonException('NaN and Infinity have no JSON form');
        }
        if ($number === 0.0) {
            return '0';
        }

        // PHP's shortest round-trip digits (serialize_precision -1), laid out the ECMAScript way.
        $precision = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');
        try {
            $shortest = json_encode($number, JSON_THROW_ON_ERROR);
        } finally {
            ini_set('serialize_precision', $precision === false ? '-1' : $precision);
        }
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?(?:[eE]([+-]?\d+))?$/', $shortest, $m) !== 1) {
            throw new JsonException("unexpected float form {$shortest}");
        }
        [$sign, $int, $frac, $exp] = [$m[1], $m[2], $m[3] ?? '', (int) ($m[4] ?? '0')];
        $all = $int.$frac;
        $lead = strlen($all) - strlen(ltrim($all, '0'));
        $digits = rtrim(substr($all, $lead), '0');
        $k = strlen($digits);
        $n = strlen($int) - $lead + $exp;

        if ($k <= $n && $n <= 21) {
            $text = $digits.str_repeat('0', $n - $k);
        } elseif ($n > 0 && $n <= 21) {
            $text = substr($digits, 0, $n).'.'.substr($digits, $n);
        } elseif ($n > -6 && $n <= 0) {
            $text = '0.'.str_repeat('0', -$n).$digits;
        } else {
            $e = $n - 1;
            $text = $digits[0].($k > 1 ? '.'.substr($digits, 1) : '').'e'.($e < 0 ? '-' : '+').abs($e);
        }

        return $sign.$text;
    }

    private static function write(mixed $value, string $indent): string
    {
        if ($value instanceof JsonSerializable) {
            $value = $value->jsonSerialize();
        }

        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => self::number($value),
            is_string($value) => json_encode($value, self::FLAGS),
            is_array($value) && array_is_list($value) => self::writeList($value, $indent),
            is_array($value) => self::writeObject($value, $indent),
            $value instanceof stdClass => self::writeObject(get_object_vars($value), $indent),
            default => throw new JsonException('no JSON form for '.get_debug_type($value)),
        };
    }

    /** @param list<mixed> $items */
    private static function writeList(array $items, string $indent): string
    {
        if ($items === []) {
            return '[]';
        }
        $inner = $indent.'  ';
        $lines = array_map(static fn (mixed $item): string => $inner.self::write($item, $inner), $items);

        return "[\n".implode(",\n", $lines)."\n".$indent.']';
    }

    /** @param array<array-key, mixed> $members */
    private static function writeObject(array $members, string $indent): string
    {
        if ($members === []) {
            return '{}';
        }
        $keys = array_map(strval(...), array_keys($members));
        usort($keys, self::compareKeys(...));
        $inner = $indent.'  ';
        $lines = [];
        foreach ($keys as $key) {
            $lines[] = $inner.json_encode($key, self::FLAGS).': '.self::write($members[$key], $inner);
        }

        return "{\n".implode(",\n", $lines)."\n".$indent.'}';
    }

    private static function utf16(string $text): string
    {
        return mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
    }
}
