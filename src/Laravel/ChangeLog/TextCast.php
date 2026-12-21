<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\ChangeLog;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Grammars\MySqlGrammar;

/**
 * A column as text, so keys of any column type compare (PostgreSQL compares no text with an
 * integer). The column is a declared table and column name, quoted by the grammar.
 *
 * @internal
 */
final readonly class TextCast implements Expression
{
    public function __construct(private string $column) {}

    public function getValue(Grammar $grammar): string
    {
        // MariaDbGrammar extends MySqlGrammar.
        $type = $grammar instanceof MySqlGrammar ? 'CHAR' : 'TEXT';

        return 'CAST('.$grammar->wrap($this->column)." AS {$type})";
    }
}
