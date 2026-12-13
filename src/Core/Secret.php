<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

use JsonSerializable;
use LogicException;
use Stringable;

/**
 * A value that must never leave the server: an API key, a token, a password hash (XIT-154).
 *
 * Encoding it always fails, so a `Secret` that ends up in a page, a cell, a form value or a JSON
 * answer fails the render instead of reaching the client. Printing, dumping, serializing and
 * exporting show `[redacted]` or fail.
 *
 * @template T
 */
final class Secret implements JsonSerializable, Stringable
{
    /**
     * The values live outside the objects, so no dump, export or `(array)` cast of a `Secret`
     * can show one.
     *
     * @var \WeakMap<self<mixed>, mixed>|null
     */
    private static ?\WeakMap $values = null;

    /** @param T $value */
    public function __construct(#[\SensitiveParameter] mixed $value)
    {
        self::$values ??= new \WeakMap;
        self::$values[$this] = $value;
    }

    /** @return T the value, for the server-side code that needs it */
    public function expose(): mixed
    {
        /** @var T */
        return self::$values[$this] ?? null;
    }

    public function __clone()
    {
        throw new LogicException('a Secret is not cloned');
    }

    /** @throws LogicException always */
    public function jsonSerialize(): never
    {
        throw new LogicException('a Secret is never serialized: mask it or leave it out of the page');
    }

    public function __toString(): string
    {
        return '[redacted]';
    }

    /** @return array{value: string} */
    public function __debugInfo(): array
    {
        return ['value' => '[redacted]'];
    }

    /** @throws LogicException always */
    public function __serialize(): never
    {
        throw new LogicException('a Secret is never serialized');
    }

    /**
     * @param  array<mixed>  $data
     *
     * @throws LogicException always
     */
    public function __unserialize(array $data): never
    {
        throw new LogicException('a Secret is never unserialized');
    }

    /**
     * @param  array<string, mixed>  $properties
     *
     * @throws LogicException always
     */
    public static function __set_state(array $properties): never
    {
        throw new LogicException('a Secret is never exported');
    }
}
