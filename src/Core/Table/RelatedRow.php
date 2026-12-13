<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use stdClass;
use Xite\Xitekit\Core\Key;

/**
 * One related record in `included` (`table-data.schema.json#/$defs/relatedRow`): its key and
 * the cells of the related resource's columns the actor may see. Build it with
 * {@see forTable()} so the related table's visibility and masks apply.
 */
final readonly class RelatedRow
{
    /** @param array<string, Cell> $cells */
    private function __construct(public Key $key, public array $cells) {}

    /**
     * A related record as the actor sees it in `$table`, the related resource's table built and
     * authorized for the actor: cells of hidden columns dropped, a cell of a masked column
     * refused unless masked (D113). The record itself must come from the related scope.
     *
     * @param  array<string, Cell>  $cells
     */
    public static function forTable(Table $table, int|string|Key $key, array $cells): self
    {
        $row = Row::of($key);
        foreach ($cells as $name => $cell) {
            $row->cell((string) $name, $cell);
        }
        $visible = $table->visibleData(TableData::of([$row], TableMeta::paginate(1, 1, 1)));

        // A quick filter belongs to the related table's page, not to `included`.
        return new self($visible->rows[0]->key, array_map(static fn (Cell $cell): Cell => $cell->withoutQuickFilter(), $visible->rows[0]->cells));
    }

    /** @return array{key: int|string, cells: array<string, mixed>|stdClass} */
    public function toArray(): array
    {
        $cells = [];
        foreach ($this->cells as $name => $cell) {
            $cells[$name] = $cell->toArray();
        }

        return ['key' => $this->key->value, 'cells' => $cells === [] ? new stdClass : $cells];
    }
}
