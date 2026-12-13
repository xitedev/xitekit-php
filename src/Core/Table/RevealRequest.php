<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Validate;

/**
 * The body of `POST {endpoint}/reveal` (`reveal.schema.json#/$defs/request`, §6a.5): the row
 * key and the column name. Order of checks on the server: a `revealable` masked column the actor
 * is sent ({@see Table::revealableColumn()}, else `404`), the row through the actor's scope
 * (`404`), the reveal right (`403`), the audit entry, and only then the value.
 */
final readonly class RevealRequest
{
    private function __construct(public Key $key, public string $column) {}

    /** @throws InvalidArgumentException for a key or column name that breaks the schema */
    public static function of(int|string|Key $key, string $column): self
    {
        if (! Validate::name($column)) {
            throw new InvalidArgumentException('reveal: the column is not a name');
        }

        return new self($key instanceof Key ? $key : Key::of($key), $column);
    }

    /**
     * Reads a decoded JSON body (`json_decode($body)`): exactly `{key, column}`.
     *
     * @throws InvalidArgumentException for a body that breaks the request schema (a 400)
     */
    public static function fromJson(mixed $body): self
    {
        if (! is_object($body)) {
            throw new InvalidArgumentException('reveal: the body is `{key, column}`');
        }
        $fields = get_object_vars($body);
        ksort($fields);
        if (array_keys($fields) !== ['column', 'key'] || ! is_string($fields['column']) || ! is_int($fields['key']) && ! is_string($fields['key'])) {
            throw new InvalidArgumentException('reveal: the body is `{key, column}`');
        }

        return self::of($fields['key'], $fields['column']);
    }

    /** @return array{key: int|string, column: string} */
    public function toArray(): array
    {
        return ['key' => $this->key->value, 'column' => $this->column];
    }
}
