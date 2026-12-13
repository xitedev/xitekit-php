<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/**
 * The opt-in controls of a table widget (`dashboard.schema.json#/$defs/tableFeatures`); every
 * flag is off unless set, and no features means all off.
 */
final readonly class TableFeatures
{
    public function __construct(
        public bool $pagination = false,
        public bool $sort = false,
        public bool $filters = false,
        public bool $search = false,
        public bool $selection = false,
        public bool $reorder = false,
        public bool $history = false,
    ) {}

    /**
     * D92: these features with row reordering on when `$table`, the table the widget's `url`
     * answers, can be reordered by `$orderColumn` ({@see Table::reorderProblem()}); otherwise
     * with it off (fail closed). The application still owes item 2's data duties: the lazy
     * query without `sort` orders by `$orderColumn` ascending, then key; the order values of
     * those rows are distinct; and the reorder endpoint is scoped exactly like the widget's
     * rows (on a detail page, to its record). A widget answered with a pinned sort cannot
     * reorder: do not combine the two.
     */
    public function reorderFor(Table $table, string $orderColumn): self
    {
        return new self($this->pagination, $this->sort, $this->filters, $this->search, $this->selection,
            $table->reorderProblem($orderColumn) === null, $this->history);
    }

    /** @return array<string, true> */
    public function toArray(): array
    {
        $on = [];
        foreach (get_object_vars($this) as $name => $flag) {
            if ($flag === true) {
                $on[(string) $name] = true;
            }
        }

        return $on;
    }
}
