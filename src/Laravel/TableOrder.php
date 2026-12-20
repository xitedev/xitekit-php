<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use LogicException;
use Pdo\Sqlite;
use Xite\Xitekit\Core\Table\OrderKey;
use Xite\Xitekit\Core\Table\SqlDialect;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableQuery;
use Xite\Xitekit\Core\Text;

/**
 * D247: orders a query the same way on PostgreSQL, MySQL, MariaDB and SQLite: the applied sort
 * keys with NULLs last in both directions (first for a column built with `sortNullsFirst()`),
 * then the resource key ascending, so pages neither repeat nor skip a row. The key gets the same
 * `IS NULL` term as any other key (as the reference does); a key column is never NULL. Use it for a table's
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
     * Adds the order of `$query` ({@see TableQuery::order()}) to `$rows`, after any order the
     * query already has (call `reorder()` first to replace it). `$columns` maps a sort key to the
     * application's column: a plain or qualified column name (`brands.name`), wrapped by the
     * connection's grammar, or an `Expression` (`DB::raw('coalesce(a, b)')`, the application's own
     * SQL) used as it is; a key it does not name is its own column. The keys come from the parsed
     * query, so only allowed sort keys reach SQL. An engine's rank order adds nothing. The order
     * is meant for offset pages (`forPage`, `paginate`), not `cursorPaginate()`.
     *
     * @template T of EloquentBuilder<covariant Model>|QueryBuilder
     *
     * @param  T  $rows
     * @param  array<string, mixed>  $columns  column names (string) or Expression values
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
     * @param  array<string, mixed>  $columns  column names (string) or Expression values
     * @return T
     */
    public static function by(EloquentBuilder|QueryBuilder $rows, array $order, array $columns = []): EloquentBuilder|QueryBuilder
    {
        $base = $rows instanceof EloquentBuilder ? $rows->getQuery() : $rows;
        $connection = $base->getConnection();
        $dialect = self::dialect($connection instanceof Connection ? $connection->getDriverName() : '');
        foreach ($order as $orderKey) {
            $column = $columns[$orderKey->key] ?? $orderKey->key;
            $expression = match (true) {
                $column instanceof Expression => (string) $column->getValue($base->getGrammar()),
                is_string($column) => $base->getGrammar()->wrap($column),
                default => throw new LogicException("xitekit: the column of sort key `{$orderKey->key}` is neither a name nor an Expression"),
            };
            // The grammar wraps a column name, an Expression is the application's own SQL, and the
            // rest of the term is fixed text.
            $base->orderByRaw($orderKey->sql($expression, $dialect)); // @phpstan-ignore argument.type
        }

        return $rows;
    }

    /**
     * D247 item 3 on SQLite: registers `xk_fold(text)`, the lowercase and Latin-only accent
     * folding of {@see Text::foldAccents()}, on `$connection`, for a `foldAccents` search that
     * compares `xk_fold(column) LIKE ?` with a folded term. PostgreSQL and MySQL need an
     * application function or a folded generated column instead (D247 item 3).
     */
    public static function registerSqliteFold(Connection $connection): void
    {
        $pdo = $connection->getPdo();
        if (! $pdo instanceof Sqlite) {
            throw new LogicException('xitekit: xk_fold is registered on SQLite connections only (D247)');
        }
        $pdo->createFunction('xk_fold', static fn (mixed $text): ?string => is_string($text) ? Text::foldAccents(mb_strtolower($text)) : null, 1, \PDO::SQLITE_DETERMINISTIC);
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
