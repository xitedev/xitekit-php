<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;

/**
 * A table's saved views (D246, `table.schema.json#/$defs/views`): the most views one actor
 * keeps and, per actor, the reduced state of its default view.
 */
final class TableViews
{
    public const int DEFAULT_MAX = 20;

    public const int MAX = 50;

    private ?int $max = null;

    /** @var list<array{string, string}>|null */
    private ?array $stored = null;

    public static function make(): self
    {
        return new self;
    }

    /** @throws InvalidArgumentException outside 1 to 50 */
    public function max(int $max): self
    {
        if ($max < 1 || $max > self::MAX) {
            throw new InvalidArgumentException("views max {$max} is not 1 to ".self::MAX);
        }
        $this->max = $max;

        return $this;
    }

    /**
     * The actor's default view as stored: reduced for the table as authorized when the table
     * is sent, and left out when nothing remains.
     *
     * @param  list<array{string, string}>  $stored
     */
    public function defaultState(array $stored): self
    {
        $this->stored = $stored;

        return $this;
    }

    public function limit(): int
    {
        return $this->max ?? self::DEFAULT_MAX;
    }

    /** `ui.table.views.limit`. */
    public function limitMessage(): string
    {
        return str_replace('{max}', (string) $this->limit(), ViewState::LIMIT_MESSAGE);
    }

    /** @return array{max?: int, defaultState?: list<array{string, string}>} */
    public function toArray(Table $table): array
    {
        $wire = [];
        if ($this->max !== null) {
            $wire['max'] = $this->max;
        }
        if ($this->stored !== null) {
            $kept = ViewState::reduce($table, $this->stored)->kept;
            if ($kept !== []) {
                $wire['defaultState'] = $kept;
            }
        }

        return $wire;
    }
}
