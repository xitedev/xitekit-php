<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use BackedEnum;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Name;

/**
 * What a row confirm may quote (D96): the row's key and the display text of its cells in columns
 * sent to the actor and not masked. What it read is recorded and checked again when the row is
 * sent ({@see Table::visibleData()}).
 */
final class RowNames
{
    private bool $readKey = false;

    /** @var array<string, string> */
    private array $read = [];

    /** @param array<string, Cell> $cells */
    public function __construct(private readonly Key $key, private readonly array $cells) {}

    public function key(): int|string
    {
        $this->readKey = true;

        return $this->key->value;
    }

    /**
     * The display text of the cell in `$column` (`text`, else `formatted`, else a string or
     * integer value); null for a column not sent, a masked one, or a blank cell.
     */
    public function text(string|BackedEnum $column): ?string
    {
        $column = Name::of($column);
        $text = ($this->cells[$column] ?? null)?->displayText();
        if ($text !== null) {
            $this->read[$column] = $text;
        }

        return $text;
    }

    /**
     * @internal
     *
     * @return array{key: bool, cells: array<string, string>}
     */
    public function sources(): array
    {
        return ['key' => $this->readKey, 'cells' => $this->read];
    }
}
