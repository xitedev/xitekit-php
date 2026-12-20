<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** A database for {@see OrderKey::sql()} (D247). */
enum SqlDialect: string
{
    /** PostgreSQL: `NULLS LAST` / `NULLS FIRST`. */
    case Postgres = 'pgsql';
    /** MySQL and MariaDB: `x IS NULL` as the key before `x`. */
    case MySql = 'mysql';
    /** SQLite: `x IS NULL` as the key before `x`. */
    case Sqlite = 'sqlite';
}
