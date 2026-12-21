<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\ChangeLog;

use Closure;
use InvalidArgumentException;
use Xite\Xitekit\Core\Check;

/**
 * The causer store of the change log (D249 item 7.6): the names of the users an actor may
 * see. Every other causer is "someone"; without a reach, every causer is.
 */
final class ChangeLogCausers
{
    private string $key = 'id';

    private ?Closure $reach = null;

    private function __construct(public readonly string $type, public readonly string $table, public readonly string $label) {}

    /**
     * Causers of morph name `$type` in `$table` (key `id`), named by the `$label` column.
     *
     * @throws InvalidArgumentException
     */
    public static function make(string $type, string $table, string $label): self
    {
        return new self(Check::name($type, 'causer type'), Check::name($table, 'causer table'), Check::name($label, 'causer label column'));
    }

    /**
     * The key column, `id` by default.
     *
     * @throws InvalidArgumentException
     */
    public function key(string $column): self
    {
        $this->key = Check::name($column, 'causer key column');

        return $this;
    }

    /**
     * The users the actor may see.
     *
     * @param  Closure(mixed): Reach  $reach
     */
    public function reach(Closure $reach): self
    {
        $this->reach = $reach;

        return $this;
    }

    /** @internal */
    public function keyColumn(): string
    {
        return $this->key;
    }

    /** @internal */
    public function reachOf(mixed $actor): Reach
    {
        $reach = $this->reach === null ? null : ($this->reach)($actor);

        return $reach instanceof Reach ? $reach : Reach::none();
    }
}
