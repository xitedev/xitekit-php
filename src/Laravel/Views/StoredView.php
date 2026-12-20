<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Views;

use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableView;

/** A view as the store keeps it: the state as saved (already reduced at save time). */
final readonly class StoredView
{
    /** @param list<array{string, string}> $state */
    public function __construct(public string $id, public string $name, public bool $default, public array $state) {}

    /** The view as answered: its state reduced for `$table` as authorized now. */
    public function answer(Table $table): TableView
    {
        return TableView::reduced($table, $this->id, $this->name, $this->default, $this->state);
    }
}
