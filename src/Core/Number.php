<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

use Brick\Math\BigDecimal;
use JsonSerializable;
use stdClass;
use Xite\Xitekit\Core\Json\CanonicalJson;

/**
 * JSON numbers on the wire are safe integers only (±(2^53 − 1)); fractions and larger integers
 * are decimal strings (`"12.50"`), money is `{amount, currency}`.
 */
final class Number
{
    public const int MAX_SAFE_INTEGER = 9_007_199_254_740_991;

    public const int MIN_SAFE_INTEGER = -9_007_199_254_740_991;

    private function __construct() {}

    public static function isSafe(int $value): bool
    {
        return $value >= self::MIN_SAFE_INTEGER && $value <= self::MAX_SAFE_INTEGER;
    }

    /**
     * A figure (`common.schema.json` safe integer or decimal string) for `$value`: a safe integer
     * when it has no fraction, else the shortest decimal string; negative zero is `0`.
     *
     * @throws UnsafeNumber for an integer outside the safe range
     */
    public static function figure(BigDecimal|int|string $value): int|string
    {
        $decimal = BigDecimal::of($value)->strippedOfTrailingZeros();
        if ($decimal->getScale() <= 0) {
            $text = $decimal->toScale(0)->toString();
            $int = filter_var($text, FILTER_VALIDATE_INT);
            if ($int === false || ! self::isSafe($int)) {
                throw new UnsafeNumber($text);
            }

            return $int;
        }

        return $decimal->toString();
    }

    /**
     * Whether `$text` is a canonical decimal string: `-?(0|[1-9][0-9]*)\.[0-9]*[1-9]`, at most
     * 40 characters (integers travel as numbers).
     */
    public static function isCanonicalDecimal(string $text): bool
    {
        return strlen($text) <= 40
            && preg_match('/^-?(0|[1-9][0-9]*)\.[0-9]*[1-9]$/D', $text) === 1;
    }

    /**
     * Fails on the first number in `$value` that is not a safe integer (free-form slots: form
     * values, attrs, props).
     *
     * @throws UnsafeNumber
     */
    public static function checkJson(mixed $value): void
    {
        if ($value instanceof JsonSerializable) {
            $value = $value->jsonSerialize();
        }
        if (is_float($value)) {
            throw new UnsafeNumber(is_finite($value) ? CanonicalJson::number($value) : (string) $value);
        }
        if (is_int($value) && ! self::isSafe($value)) {
            throw new UnsafeNumber((string) $value);
        }
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                self::checkJson($item);
            }
        }
    }
}
