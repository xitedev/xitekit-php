<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use stdClass;

/** @internal */
final class Secrets
{
    private const array KEYS = ['password', 'password_confirmation', 'current_password', 'code', 'recovery_code', 'token'];

    private function __construct() {}

    /**
     * Submitted secret values of a step body (passwords, codes, tokens), at least 4 bytes (no order
     * promised).
     *
     * @return list<string>
     */
    public static function submitted(mixed $body): array
    {
        $found = [];
        if ($body instanceof stdClass) {
            foreach (get_object_vars($body) as $key => $value) {
                if (is_string($value) && in_array((string) $key, self::KEYS, true)) {
                    if (strlen($value) >= 4) {
                        $found[] = $value;
                    }
                } else {
                    array_push($found, ...self::submitted($value));
                }
            }
        } elseif (is_array($body)) {
            foreach ($body as $item) {
                array_push($found, ...self::submitted($item));
            }
        }

        return $found;
    }
}
