<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\ChangeLog;

use BackedEnum;
use InvalidArgumentException;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Name;

/**
 * The rows of a table an actor reaches (D249 item 7.3): all of them (the scope bypass) or those
 * whose every column equals its value. A reach with no pair reaches no row (fail closed).
 */
final readonly class Reach
{
    /** @param  array<string, string|int|bool|null>  $where */
    private function __construct(public bool $all, public array $where) {}

    /** Every row: the actor holds the scope bypass. */
    public static function all(): self
    {
        return new self(true, []);
    }

    /** No row: the default of a subject or causer store without a declared reach. */
    public static function none(): self
    {
        return new self(false, []);
    }

    /**
     * Rows whose every column equals its value; with no pair, no row.
     *
     * @param  array<string, string|int|bool|null>  $where  column name => value
     *
     * @throws InvalidArgumentException for a column that is not a name
     */
    public static function where(array $where): self
    {
        foreach (array_keys($where) as $column) {
            Check::name((string) $column, 'change-log reach column');
        }

        return new self(false, array_map(static fn (string|int|bool|null $value): string|int|bool|null => $value, $where));
    }

    /**
     * Rows whose `$column` equals `$value`: the usual one-column tenant scope.
     *
     * @throws InvalidArgumentException
     */
    public static function team(string|BackedEnum $column, string|int|bool|null $value): self
    {
        return self::where([Name::of($column) => $value]);
    }
}
