<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;
use Xite\Xitekit\Core\Key;

/**
 * A request of `POST {endpoint}/reorder` (`table.schema.json#/$defs/reorderRequest`, D34):
 * `{op: "up" | "down", key}` or `{op: "order", keys}` with 2 to 500 keys, no row twice by
 * `String(key)`. Moving rows is the application's: every key through the actor scope first (any
 * outside is a 404 for the whole call), then the reorder ability (403); success is 204 (S9).
 */
final readonly class ReorderRequest
{
    public const int MAX_KEYS = 500;

    /** @param list<Key> $keys */
    private function __construct(public string $op, public array $keys) {}

    public static function up(int|string|Key $key): self
    {
        return new self('up', [self::key($key)]);
    }

    public static function down(int|string|Key $key): self
    {
        return new self('down', [self::key($key)]);
    }

    /** @param list<int|string|Key> $keys */
    public static function order(array $keys): self
    {
        $keys = array_map(self::key(...), $keys);
        if (count($keys) < 2 || count($keys) > self::MAX_KEYS) {
            throw new InvalidArgumentException('reorder: `order` names 2 to '.self::MAX_KEYS.' keys');
        }
        $texts = array_map(static fn (Key $key): string => (string) $key->value, $keys);
        if (count(array_unique($texts)) !== count($texts)) {
            throw new InvalidArgumentException('reorder: `order` names a key twice');
        }

        return new self('order', $keys);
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
        if (! is_array($body) || ! is_string($body['op'] ?? null)) {
            throw new InvalidArgumentException('reorder: the body has an `op`');
        }
        $members = array_keys($body);
        sort($members);
        $op = $body['op'];
        if (in_array($op, ['up', 'down'], true)) {
            if ($members !== ['key', 'op'] || ! (is_int($body['key']) || is_string($body['key']))) {
                throw new InvalidArgumentException('reorder: `up` and `down` carry `key` and no `keys`');
            }

            return $op === 'up' ? self::up($body['key']) : self::down($body['key']);
        }
        if ($op !== 'order' || $members !== ['keys', 'op'] || ! is_array($body['keys']) || ! array_is_list($body['keys'])) {
            throw new InvalidArgumentException('reorder: `order` carries `keys` and no `key`');
        }
        foreach ($body['keys'] as $key) {
            if (! is_int($key) && ! is_string($key)) {
                throw new InvalidArgumentException('reorder: a key is an integer or a string');
            }
        }

        /** @var list<int|string> $keys */
        $keys = $body['keys'];

        return self::order($keys);
    }

    /** @return array{op: string, key?: int|string, keys?: list<int|string>} */
    public function toArray(): array
    {
        return $this->op === 'order'
            ? ['op' => 'order', 'keys' => array_map(static fn (Key $key): int|string => $key->value, $this->keys)]
            : ['op' => $this->op, 'key' => $this->keys[0]->value];
    }

    private static function key(int|string|Key $key): Key
    {
        try {
            return $key instanceof Key ? $key : Key::of($key);
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException('reorder: '.$error->getMessage(), 0, $error);
        }
    }
}
