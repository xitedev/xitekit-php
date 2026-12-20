<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** One key of the rows' order (D247, {@see TableQuery::order()}). */
final readonly class OrderKey
{
    /**
     * @param  string  $key  a column's sort key, or the resource key
     * @param  bool  $nullsFirst  NULLs come first in both directions; else last
     */
    public function __construct(public string $key, public bool $descending = false, public bool $nullsFirst = false) {}

    /**
     * The `ORDER BY` terms of this key for `$expression`, the application's own SQL for the
     * column (never text from the request): PostgreSQL `x ASC NULLS LAST`, MySQL, MariaDB and
     * SQLite `x IS NULL ASC, x ASC`.
     */
    public function sql(string $expression, SqlDialect $dialect): string
    {
        $direction = $this->descending ? 'DESC' : 'ASC';

        return match ($dialect) {
            SqlDialect::Postgres => "{$expression} {$direction} NULLS ".($this->nullsFirst ? 'FIRST' : 'LAST'),
            SqlDialect::MySql, SqlDialect::Sqlite => "{$expression} IS NULL ".($this->nullsFirst ? 'DESC' : 'ASC').", {$expression} {$direction}",
        };
    }

    /**
     * Compare two values of this key in memory, NULL placed as the key says; `$compare` orders
     * two values that are not NULL (default `<=>`).
     *
     * @param  (\Closure(mixed, mixed): int)|null  $compare
     */
    public function compare(mixed $a, mixed $b, ?\Closure $compare = null): int
    {
        if ($a === null || $b === null) {
            if ($a === $b) {
                return 0;
            }

            return ($a === null) === $this->nullsFirst ? -1 : 1;
        }
        $order = ($compare === null ? $a <=> $b : $compare($a, $b)) <=> 0;

        return $this->descending ? -$order : $order;
    }
}
