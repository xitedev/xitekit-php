<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;
use Xite\Xitekit\Core\Key;

/**
 * A request of `POST {endpoint}/selection` (`selection.schema.json#/$defs/request`): `add` and
 * `remove` name 1 to 1000 keys, `all`, `clear` and `toggleShowSelected` none. Keep only the keys
 * in the actor's scope ({@see retain()}) before applying it: keys outside are dropped, not an
 * error.
 */
final readonly class SelectionRequest
{
    public const int MAX_KEYS = 1000;

    private const array OPS = ['add', 'remove', 'all', 'clear', 'toggleShowSelected'];

    /** @param list<Key> $keys */
    private function __construct(public string $op, public array $keys) {}

    /** @param list<int|string|Key> $keys */
    public static function of(string $op, array $keys = []): self
    {
        if (! in_array($op, self::OPS, true)) {
            throw new InvalidArgumentException('selection: unknown op');
        }
        $keys = array_map(static fn (int|string|Key $key): Key => $key instanceof Key ? $key : Key::of($key), $keys);
        if (in_array($op, ['add', 'remove'], true)) {
            if ($keys === [] || count($keys) > self::MAX_KEYS) {
                throw new InvalidArgumentException("selection: `{$op}` names 1 to ".self::MAX_KEYS.' keys');
            }
        } elseif ($keys !== []) {
            throw new InvalidArgumentException('selection: `all`, `clear` and `toggleShowSelected` take no `keys`');
        }

        return new self($op, $keys);
    }

    /**
     * Reads a decoded JSON body. Decode objects as `stdClass` (`json_decode($body)`): a PHP array
     * cannot tell `{"0": 1}` from `[1]`.
     *
     * @throws InvalidArgumentException for a body that breaks the request schema (a 400)
     */
    public static function fromJson(mixed $body): self
    {
        $body = is_object($body) ? get_object_vars($body) : $body;
        if (! is_array($body) || array_is_list($body) && $body !== [] || ! is_string($body['op'] ?? null) || array_diff(array_keys($body), ['op', 'keys']) !== []) {
            throw new InvalidArgumentException('selection: the body is `{op, keys?}`');
        }
        if (in_array($body['op'], ['add', 'remove'], true) && ! array_key_exists('keys', $body)) {
            throw new InvalidArgumentException('selection: `add` and `remove` need `keys`');
        }
        $keys = $body['keys'] ?? [];
        if (array_key_exists('keys', $body) && (! is_array($keys) || ! array_is_list($keys) || $keys === [])) {
            throw new InvalidArgumentException('selection: `keys` is a non-empty list');
        }
        foreach (is_array($keys) ? $keys : [] as $key) {
            if (! is_int($key) && ! is_string($key)) {
                throw new InvalidArgumentException('selection: a key is an integer or a string');
            }
        }

        /** @var list<int|string> $keys */
        return self::of($body['op'], $keys);
    }

    /** The request with only the keys for which `$inScope` holds. */
    public function retain(callable $inScope): self
    {
        return new self($this->op, array_values(array_filter($this->keys, static fn (Key $key): bool => (bool) $inScope($key))));
    }

    /** @return array{op: string, keys?: list<int|string>} */
    public function toArray(): array
    {
        $wire = ['op' => $this->op];
        if ($this->keys !== []) {
            $wire['keys'] = array_map(static fn (Key $key): int|string => $key->value, $this->keys);
        }

        return $wire;
    }
}
