<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use LogicException;
use Xite\Xitekit\Core\Table\OrderKey;
use Xite\Xitekit\Core\Table\SqlDialect;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableQuery;

/**
 * D247: orders a query the same way on PostgreSQL, MySQL, MariaDB and SQLite: the applied sort
 * keys with NULLs last in both directions (first for a column built with `sortNullsFirst()`),
 * then the resource key ascending, so pages neither repeat nor skip a row. Use it for a table's
 * data call, a widget table and an export alike.
 *
 * ```php
 * TableOrder::apply($rows, $query, $table, 'id', ['brand' => 'brands.name']);
 * ```
 */
final class TableOrder
{
    private function __construct() {}

    /**
     * Adds the order of `$query` ({@see TableQuery::order()}) to `$rows`. `$columns` maps a sort
     * key to the application's column (dotted `table.column` allowed); a key it does not name is
     * its own column. The keys come from the parsed query, so only allowed sort keys reach SQL,
     * and every column is wrapped by the connection's grammar. An engine's rank order adds
     * nothing.
     *
     * @template T of EloquentBuilder<covariant Model>|QueryBuilder
     *
     * @param  T  $rows
     * @param  array<string, string>  $columns
     * @return T
     */
    public static function apply(EloquentBuilder|QueryBuilder $rows, TableQuery $query, Table $table, string $key, array $columns = []): EloquentBuilder|QueryBuilder
    {
        if ($query->rankOrder($table)) {
            return $rows;
        }

        return self::by($rows, $query->order($table, $key), $columns);
    }

    /**
     * Adds `$order` to `$rows`.
     *
     * @template T of EloquentBuilder<covariant Model>|QueryBuilder
     *
     * @param  T  $rows
     * @param  list<OrderKey>  $order
     * @param  array<string, string>  $columns
     * @return T
     */
    public static function by(EloquentBuilder|QueryBuilder $rows, array $order, array $columns = []): EloquentBuilder|QueryBuilder
    {
        $base = $rows instanceof EloquentBuilder ? $rows->getQuery() : $rows;
        $connection = $base->getConnection();
        $dialect = self::dialect($connection instanceof Connection ? $connection->getDriverName() : '');
        foreach ($order as $orderKey) {
            // The grammar wraps the column; the rest of the term is fixed text.
            $base->orderByRaw($orderKey->sql($base->getGrammar()->wrap($columns[$orderKey->key] ?? $orderKey->key), $dialect)); // @phpstan-ignore argument.type
        }

        return $rows;
    }

    /** The dialect of a Laravel driver name; another database has no D247 order here. */
    public static function dialect(string $driver): SqlDialect
    {
        return match ($driver) {
            'pgsql' => SqlDialect::Postgres,
            'mysql', 'mariadb' => SqlDialect::MySql,
            'sqlite' => SqlDialect::Sqlite,
            default => throw new LogicException("xitekit: no NULLS-last order for the `{$driver}` database driver (D247)"),
        };
    }
}
