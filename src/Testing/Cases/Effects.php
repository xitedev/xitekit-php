<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use stdClass;

/** How the runner compares database rows with the expected `effects.db` (D104, D142). */
final class Effects
{
    private function __construct() {}

    /**
     * A number and its decimal text are the same value (a text key column reads as text);
     * otherwise JSON equality.
     */
    public static function sameValue(mixed $a, mixed $b): bool
    {
        if (JsonValue::equal($a, $b)) {
            return true;
        }
        if ((is_int($a) || is_float($a)) && is_string($b)) {
            return self::numberText($a) === $b;
        }
        if ((is_int($b) || is_float($b)) && is_string($a)) {
            return self::numberText($b) === $a;
        }

        return false;
    }

    /** `$a` and `$b` as {@see sameValue()}, or both JSON text of the same list (D142). */
    public static function sameJson(mixed $a, mixed $b): bool
    {
        if (self::sameValue($a, $b)) {
            return true;
        }
        $parse = static function (mixed $value): array {
            if (! is_string($value)) {
                return [false, null];
            }
            $decoded = json_decode($value, false);

            return json_last_error() === JSON_ERROR_NONE && is_array($decoded) ? [true, $decoded] : [false, null];
        };
        [$okA, $listA] = $parse($a);
        [$okB, $listB] = $parse($b);

        return $okA && $okB && JsonValue::equal($listA, $listB);
    }

    /**
     * How `$got` differs from `$want`: rows matched by `id`, each compared on its own listed
     * columns; a row missing on either side is a difference. `$jsonColumns` hold a repeater
     * as JSON text (D142).
     *
     * @param  list<stdClass>  $want
     * @param  list<stdClass>  $got
     * @param  list<string>  $jsonColumns
     * @return list<string>
     */
    public static function rowsProblems(string $table, array $want, array $got, array $jsonColumns = []): array
    {
        $problems = [];
        if (count($want) !== count($got)) {
            $problems[] = sprintf('effects: %s has %d rows, expected %d', $table, count($got), count($want));
        }
        foreach ($want as $row) {
            $id = $row->id ?? null;
            $actual = self::find($got, $id);
            if ($actual === null) {
                $problems[] = sprintf('effects: %s has no row %s', $table, JsonValue::show($id));

                continue;
            }
            foreach (get_object_vars($row) as $column => $value) {
                $column = (string) $column;
                $mine = $actual->{$column} ?? null;
                $equal = in_array($column, $jsonColumns, true) ? self::sameJson($mine, $value) : self::sameValue($mine, $value);
                if (! $equal) {
                    $problems[] = sprintf('effects: %s row %s: %s %s, expected %s', $table, JsonValue::show($id), $column, JsonValue::show($mine), JsonValue::show($value));
                }
            }
        }

        return $problems;
    }

    /**
     * Rows of `$got` the case does not list must stay as seeded (on the listed columns) and no
     * row may appear that the seed did not hold.
     *
     * @param  list<stdClass>  $want
     * @param  list<stdClass>  $seeded
     * @param  list<stdClass>  $got
     * @return list<string>
     */
    public static function unlistedProblems(string $table, array $want, array $seeded, array $got): array
    {
        $problems = [];
        foreach ($got as $row) {
            $id = $row->id ?? null;
            if (self::find($want, $id) !== null) {
                continue;
            }
            $seed = self::find($seeded, $id);
            if ($seed === null) {
                $problems[] = sprintf('effects: %s has an unseeded row %s', $table, JsonValue::show($id));
            } elseif (! JsonValue::equal($seed, $row)) {
                $problems[] = sprintf('effects: %s row %s changed: %s, seeded %s', $table, JsonValue::show($id), JsonValue::show($row), JsonValue::show($seed));
            }
        }

        return $problems;
    }

    /** @param list<stdClass> $rows */
    private static function find(array $rows, mixed $id): ?stdClass
    {
        foreach ($rows as $row) {
            if (self::sameValue($row->id ?? null, $id)) {
                return $row;
            }
        }

        return null;
    }

    /** Decimal text of a number; a float in exponent form reads as PHP writes it (`1.0e+25`), not as serde. */
    private static function numberText(int|float $number): string
    {
        return (string) json_encode($number, JSON_PRESERVE_ZERO_FRACTION);
    }
}
