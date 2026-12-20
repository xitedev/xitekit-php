<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Dashboard;

use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableData;
use Xite\Xitekit\Core\Table\TableFeatures;

/**
 * A `table` widget: a table with its first page in the page, or loaded from a URL (answer
 * `TableWidgetResponse`). Every table rule applies unchanged; the widget's `table.id` is never
 * the id of a full-page table (D17). Interactive controls are opt-in through `features()`; an
 * embedded widget may only switch on `selection`.
 */
final class TableWidget extends Widget
{
    /** Ids a history widget may not take: the page query's own names (D72, D112). */
    public const array RESERVED_HISTORY_IDS = ['filter', 'search', 'sort', 'page', 'strict'];

    private ?string $title = null;

    private ?TableFeatures $features = null;

    /** @internal use `Widget::table()` or `lazyTable()` */
    public function __construct(string $id, private ?Table $table, private readonly ?TableData $data, private readonly ?string $url)
    {
        parent::__construct($id);
        self::oneSource($table, $url);
        if (($table === null) !== ($data === null)) {
            throw new InvalidArgumentException("table widget `{$id}`: an embedded table comes with its data");
        }
    }

    public function title(string $title): self
    {
        $this->title = Check::title($title, "table widget `{$this->id}` title");

        return $this;
    }

    /** @throws InvalidArgumentException */
    public function features(TableFeatures $features): self
    {
        if ($this->table !== null) {
            foreach (['pagination', 'sort', 'filters', 'search', 'history', 'reorder'] as $flag) {
                if ($features->{$flag}) {
                    throw new InvalidArgumentException("embedded table widget `{$this->id}` cannot enable `{$flag}`; use a lazy widget");
                }
            }
        }
        if ($features->history && in_array($this->id, self::RESERVED_HISTORY_IDS, true)) {
            throw new InvalidArgumentException("history widget id `{$this->id}` is a bare table key; choose another id (D72, D112)");
        }
        $this->features = $features;

        return $this;
    }

    /**
     * The embedded table, `null` for a lazy widget (D248 `describe-page`).
     *
     * @internal
     */
    public function embeddedTable(): ?Table
    {
        return $this->table;
    }

    public function authorize(Permissions $permissions): void
    {
        parent::authorize($permissions);
        $this->table?->authorize($permissions);
    }

    public function __clone()
    {
        parent::__clone();
        if ($this->table !== null) {
            $this->table = clone $this->table;
        }
    }

    protected function type(): string
    {
        return 'table';
    }

    protected function body(): array
    {
        $features = $this->features?->toArray();

        return self::compact([
            'title' => $this->title,
            'features' => $features === null ? null : (object) $features,
            'table' => $this->table?->toArray(),
            'data' => $this->table !== null && $this->data !== null ? $this->table->visibleData($this->data)->toArray() : null,
            'url' => $this->url,
        ]);
    }
}
