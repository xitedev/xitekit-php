<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Closure;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Xite\Xitekit\Core\Access\Scope;
use Xite\Xitekit\Core\Key;

/**
 * A {@see Scope} over a query already narrowed to the actor (`Item::query()->where('team_id',
 * $team)` or a query builder): a key is looked up inside that query, so a record outside it is
 * never read. Integer key columns read a string key through {@see Key::fromUrl()} (D102), text
 * key columns match the exact string. A record answers a key only when it carries that key
 * value (select the key column); the query is cloned per call.
 *
 * ```php
 * $scope = BuilderScope::over(fn () => Item::query()->where('team_id', $actor->team_id));
 * $item = Records::reachParam($request, 'item', $scope)->record;
 * ```
 *
 * @implements Scope<Model|\stdClass>
 */
final readonly class BuilderScope implements Scope
{
    /** @param Closure(): (EloquentBuilder<covariant Model>|QueryBuilder) $query */
    private function __construct(private Closure $query, private string $keyColumn, private bool $integerKeys) {}

    /**
     * @param  Closure(): (EloquentBuilder<covariant Model>|QueryBuilder)  $query  a fresh scoped query per call
     * @param  string  $keyColumn  the key column (`id`); an Eloquent query qualifies it with its table
     * @param  bool  $integerKeys  whether the key column holds integers
     */
    public static function over(Closure $query, string $keyColumn = 'id', bool $integerKeys = true): self
    {
        return new self($query, $keyColumn, $integerKeys);
    }

    public function reach(Key $key): mixed
    {
        $value = $this->stored($key);
        if ($value === null) {
            return null;
        }
        $query = $this->fresh();
        $record = $query->where($this->column($query), $value)->first();

        // The row must carry the key asked for: a collation that folds case or pads would
        // otherwise answer another row.
        return $record !== null && $this->keyOf($record) === $value ? $record : null;
    }

    public function reachMany(array $keys): iterable
    {
        /** @var array<int|string, list<Key>> $wanted */
        $wanted = [];
        foreach ($keys as $key) {
            $value = $this->stored($key);
            if ($value !== null) {
                $wanted[$value][] = $key;
            }
        }
        if ($wanted === []) {
            return [];
        }
        $query = $this->fresh();
        $found = [];
        foreach ($query->whereIn($this->column($query), array_keys($wanted))->get() as $record) {
            $value = $this->keyOf($record);
            if ($value === null || ! isset($wanted[$value])) {
                continue;
            }
            foreach ($wanted[$value] as $key) {
                $found[] = [$key, $record];
            }
            unset($wanted[$value]);
        }

        return $found;
    }

    /**
     * A clone of the scoped query whose own conditions sit in one group, so the key condition
     * added next narrows the whole scope: a top-level `orWhere` would otherwise bind only to it.
     *
     * @return EloquentBuilder<covariant Model>|QueryBuilder
     */
    private function fresh(): EloquentBuilder|QueryBuilder
    {
        $query = clone ($this->query)();
        $base = $query instanceof EloquentBuilder ? $query->getQuery() : $query;
        if ($base->wheres !== []) {
            $group = $base->forNestedWhere();
            $group->wheres = $base->wheres;
            $group->bindings['where'] = $base->bindings['where'];
            $base->wheres = [];
            $base->bindings['where'] = [];
            $base->addNestedWhereQuery($group);
        }

        return $query;
    }

    /** The key value a record carries, as this key column stores it; null when it has none. */
    private function keyOf(object $record): int|string|null
    {
        $stored = $record instanceof Model ? $record->getAttribute($this->keyColumn) : ($record->{$this->keyColumn} ?? null);

        return self::normalized($stored, $this->integerKeys);
    }

    /** The stored value `$key` names, null when it can name no row of this key column. */
    private function stored(Key $key): int|string|null
    {
        if (! $this->integerKeys) {
            return is_string($key->value) ? $key->value : null;
        }
        if (is_int($key->value)) {
            return $key->value;
        }
        $read = Key::fromUrl($key->value);

        return $read !== null && is_int($read->value) ? $read->value : null;
    }

    private static function normalized(mixed $stored, bool $integerKeys): int|string|null
    {
        if ($integerKeys) {
            return is_int($stored) ? $stored : (is_string($stored) && preg_match('/^-?(0|[1-9][0-9]*)$/D', $stored) === 1 ? (int) $stored : null);
        }

        return is_string($stored) ? $stored : null;
    }

    private function column(BuilderContract $query): string
    {
        return $query instanceof EloquentBuilder ? $query->qualifyColumn($this->keyColumn) : $this->keyColumn;
    }
}
