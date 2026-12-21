<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

use BackedEnum;
use InvalidArgumentException;

/**
 * A column, field or filter name given as text or as a case of a string-backed enum (such as the
 * `xitekit:columns` enums): the builders take either and send the same name.
 */
final class Name
{
    private function __construct() {}

    /** @throws InvalidArgumentException for an int-backed enum case */
    public static function of(string|BackedEnum $name): string
    {
        if (is_string($name)) {
            return $name;
        }
        if (! is_string($name->value)) {
            throw new InvalidArgumentException(sprintf('%s::%s is int-backed: a name must be a string-backed enum case', $name::class, $name->name));
        }

        return $name->value;
    }

    /**
     * @param  iterable<string|BackedEnum>  $names
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    public static function all(iterable $names): array
    {
        $out = [];
        foreach ($names as $name) {
            $out[] = self::of($name);
        }

        return $out;
    }
}
