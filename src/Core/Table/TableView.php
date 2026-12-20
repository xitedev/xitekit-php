<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;

/** One saved view as the server answers it (`table.schema.json#/$defs/view`). */
final readonly class TableView
{
    /** @param list<array{string, string}> $state the state reduced for the actor */
    private function __construct(public string $id, public string $name, public bool $default, public array $state) {}

    /**
     * A view as stored, its state reduced for `$table` (as authorized for the actor).
     *
     * @param  list<array{string, string}>  $stored
     *
     * @throws InvalidArgumentException for an id or name that breaks the schema
     */
    public static function reduced(Table $table, string $id, string $name, bool $default, array $stored): self
    {
        if (! ViewState::isId($id)) {
            throw new InvalidArgumentException('a view id is 16 to 64 of A-Z a-z 0-9 _ -');
        }
        if (ViewState::cleanName($name) !== $name) {
            throw new InvalidArgumentException('a view name is 1 to 60 trimmed code points without control characters');
        }

        return new self($id, $name, $default, ViewState::reduce($table, $stored)->kept);
    }

    /** @return array{id: string, name: string, default: bool, state: list<array{string, string}>} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'default' => $this->default, 'state' => $this->state];
    }
}
