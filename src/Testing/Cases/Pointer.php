<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use stdClass;

/**
 * RFC 6901 JSON pointers over decoded JSON (objects as `stdClass`, arrays as lists).
 *
 * @internal
 */
final class Pointer
{
    private function __construct() {}

    /** @return array{bool, mixed} whether `$pointer` names a value of `$document`, and that value */
    public static function get(mixed $document, string $pointer): array
    {
        if ($pointer === '') {
            return [true, $document];
        }
        if (! str_starts_with($pointer, '/')) {
            return [false, null];
        }
        $value = $document;
        foreach (explode('/', substr($pointer, 1)) as $token) {
            $token = str_replace(['~1', '~0'], ['/', '~'], $token);
            if ($value instanceof stdClass) {
                if (! property_exists($value, $token)) {
                    return [false, null];
                }
                $value = $value->{$token};
            } elseif (is_array($value) && array_is_list($value)) {
                if (preg_match('/^(0|[1-9][0-9]*)$/D', $token) !== 1 || ! array_key_exists((int) $token, $value)) {
                    return [false, null];
                }
                $value = $value[(int) $token];
            } else {
                return [false, null];
            }
        }

        return [true, $value];
    }
}
