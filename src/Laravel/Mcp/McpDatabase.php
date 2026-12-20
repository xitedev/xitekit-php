<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The connection of the MCP tables. A database error is rethrown without its SQL and bindings,
 * so token digests, names and idempotency keys never reach a log; a unique-key race is rethrown
 * as it is, for the caller to settle.
 */
final readonly class McpDatabase
{
    public function __construct(private ?string $connection = null) {}

    public function table(string $name): Builder
    {
        return $this->connection()->table($name);
    }

    public function connection(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $query
     * @return T
     */
    public function run(Closure $query): mixed
    {
        try {
            return $query();
        } catch (UniqueConstraintViolationException $race) {
            throw $race;
        } catch (QueryException $error) {
            throw new RuntimeException('the MCP store failed (SQLSTATE '.(string) $error->getCode().')');
        }
    }

    /**
     * Runs `$work` in a transaction, rethrowing database errors as {@see run()} does.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function transaction(Closure $work): mixed
    {
        return $this->run(fn (): mixed => $this->connection()->transaction($work));
    }
}
