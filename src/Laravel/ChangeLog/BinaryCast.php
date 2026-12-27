<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\ChangeLog;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Grammars\MySqlGrammar;

/**
 * A log name compared byte for byte (D250 item 6): a case-insensitive MySQL collation would
 * read log `Orders` for `orders`.
 *
 * @internal
 */
final readonly class BinaryCast implements Expression
{
    public function __construct(private string $column) {}

    public function getValue(Grammar $grammar): string
    {
        $wrapped = $grammar->wrap($this->column);
        if ($grammar instanceof MySqlGrammar) {
            return "CAST({$wrapped} AS BINARY)";
        }

        return $wrapped;
    }
}
