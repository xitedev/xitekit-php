<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Closure;
use Xite\Xitekit\Core\Table\TableQuery;

/**
 * The keys of an engine search that passed the SQL re-check, best first, at most
 * {@see EngineSearch::MAX_CAP} ({@see EngineSearch::rank()}).
 *
 * A key read back from SQL as its decimal text (`"7"` for `7`) is the same key.
 */
final readonly class RankedKeys
{
    /** @var array<string, int> the position of each key's identity */
    private array $positions;

    /** @param list<int|string> $keys */
    public function __construct(private array $keys)
    {
        $this->positions = array_flip(array_map(self::id(...), $keys));
    }

    /**
     * Every kept key, best first: the `WHERE key IN (…)` of the answer when the call chose a
     * sort ({@see TableQuery::rankOrder()} is false).
     *
     * @return list<int|string>
     */
    public function keys(): array
    {
        return $this->keys;
    }

    /** `meta.total`: the rows inside the result, at most the cap. */
    public function total(): int
    {
        return count($this->keys);
    }

    public function isEmpty(): bool
    {
        return $this->keys === [];
    }

    public function has(int|string $key): bool
    {
        return isset($this->positions[self::id($key)]);
    }

    /**
     * The keys of page `$page` (from 1) in rank order, for an answer without a chosen sort.
     *
     * @return list<int|string>
     */
    public function page(int $page, int $perPage): array
    {
        return array_slice($this->keys, max(0, $page - 1) * max(0, $perPage), max(0, $perPage));
    }

    /**
     * `$rows` (read by key in any order) in rank order. A row whose key is not ranked is
     * dropped: only keys that passed the re-check are answered.
     *
     * @template T
     *
     * @param  iterable<T>  $rows
     * @param  Closure(T): (int|string)  $key
     * @return list<T>
     */
    public function inRankOrder(iterable $rows, Closure $key): array
    {
        $placed = [];
        foreach ($rows as $row) {
            $at = $this->positions[self::id($key($row))] ?? null;
            if ($at !== null && ! array_key_exists($at, $placed)) {
                $placed[$at] = $row;
            }
        }
        ksort($placed);

        return array_values($placed);
    }

    /** @internal the identity of a key: an integer and its decimal text are one key */
    public static function id(int|string $key): string
    {
        return is_int($key) || preg_match('/^(0|-?[1-9][0-9]*)$/D', $key) === 1 ? 'i:'.$key : 's:'.$key;
    }
}
