<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use BackedEnum;
use InvalidArgumentException;
use JsonSerializable;
use Xite\Xitekit\Core\Access\HeldPermissions;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\Breadcrumb;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Confirm;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Lint\Lint;
use Xite\Xitekit\Core\Name;
use Xite\Xitekit\Core\SecretName;
use Xite\Xitekit\Core\Spec;
use Xite\Xitekit\Core\Text;
use Xite\Xitekit\Core\Validate;

/**
 * A table page payload (`table.schema.json`).
 *
 * Entries gated with `can()` / `visibleIf()` are left out for an actor who may not use them,
 * and so is everything that names a hidden column: its filter, sort and search keys,
 * `dependsOnSensitive` entries, quick filters. Serializing checks the payload against the
 * spec's rules and the secure defaults (masked columns are never sorted, filtered or searched;
 * names that look like secrets go out masked or not at all) and fails instead of sending a
 * payload that breaks one. Call `authorize()` before serializing a table with `can()` gates.
 */
final class Table implements JsonSerializable
{
    private ?string $title = null;

    private string $endpoint;

    /** @var array<string, bool> */
    private array $can = [];

    /** @var list<Column> */
    private array $columns = [];

    /** @var list<Filter>|null */
    private ?array $filters = null;

    private ?Search $search = null;

    private ?string $sortDefault = null;

    /** @var list<string>|null */
    private ?array $sortAllowed = null;

    private ?Pagination $pagination = null;

    /** @var list<Command>|null */
    private ?array $globalButtons = null;

    /** @var list<Command>|null */
    private ?array $rowButtons = null;

    /** @var list<Command>|null */
    private ?array $actions = null;

    private bool $selectable = false;

    private ?string $orderColumn = null;

    /** @var list<TableInclude>|null */
    private ?array $includes = null;

    /** @var list<Breadcrumb>|null */
    private ?array $breadcrumbs = null;

    private ?string $i18n = null;

    private ?TableViews $views = null;

    private ?TableExport $export = null;

    private function __construct(public readonly string $id)
    {
        $this->endpoint = '/_xk/table/'.$id;
    }

    /** A table served from `/_xk/table/{id}` until `endpoint()` says otherwise. */
    public static function make(string $id): self
    {
        return new self(Check::identifier($id, 'table id'));
    }

    public function title(string $title): self
    {
        $this->title = Check::plainText($title, 'table title');

        return $this;
    }

    public function endpoint(string $endpoint): self
    {
        $this->endpoint = Check::endpoint($endpoint);

        return $this;
    }

    /** Adds copies: a column placed in two tables keeps a gate per table. */
    public function column(Column ...$columns): self
    {
        foreach ($columns as $column) {
            $this->columns[] = clone $column;
        }

        return $this;
    }

    public function filter(Filter ...$filters): self
    {
        $this->filters ??= [];
        foreach ($filters as $filter) {
            $this->filters[] = clone $filter;
        }

        return $this;
    }

    public function search(Search $search): self
    {
        $this->search = clone $search;

        return $this;
    }

    /**
     * The sort keys the client may ask for and the default sort expression (`-created_at,id`;
     * an enum case is its name ascending).
     */
    public function sort(string|BackedEnum|null $default, string|BackedEnum ...$allowed): self
    {
        $default = $default === null ? null : Name::of($default);
        $allowed = Name::all($allowed);
        if ($default !== null && ! Validate::sortExpression($default)) {
            throw new InvalidArgumentException("sort default `{$default}` is not a sort expression");
        }
        $this->sortDefault = $default;
        $this->sortAllowed = Check::uniqueNames($allowed, 'sort key', true);

        return $this;
    }

    public function perPage(int $perPage): self
    {
        $this->pagination = Pagination::of($perPage, $this->pagination?->options, $this->pagination?->mode);

        return $this;
    }

    public function pagination(Pagination $pagination): self
    {
        $this->pagination = $pagination;

        return $this;
    }

    /**
     * Rows reorder by drag (D34, D93) in the default order, which must be `$orderColumn`
     * ascending; add a `dragHandle()` column and serve `POST {endpoint}/reorder`.
     */
    public function sortableRowsBy(string|BackedEnum $orderColumn): self
    {
        $this->orderColumn = Check::path(Name::of($orderColumn), 'order column');

        return $this;
    }

    /** Rows can be selected (`POST {endpoint}/selection`). */
    public function selectable(): self
    {
        $this->selectable = true;

        return $this;
    }

    /** Add a command to the list of its scope. */
    public function command(Command ...$commands): self
    {
        foreach ($commands as $command) {
            $command = clone $command;
            match ($command->scope) {
                CommandScope::Global => $this->globalButtons[] = $command,
                CommandScope::Row => $this->rowButtons[] = $command,
                CommandScope::Bulk => $this->actions[] = $command,
            };
        }

        return $this;
    }

    /** An ability the client may show or hide UI by (`can.create`); never a security boundary. */
    public function can(string $ability, bool $allowed): self
    {
        if (preg_match('/^[a-z][A-Za-z0-9_-]*$/D', $ability) !== 1) {
            throw new InvalidArgumentException("ability `{$ability}` is not `^[a-z][A-Za-z0-9_-]*$`");
        }
        $this->can[$ability] = $allowed;

        return $this;
    }

    /** A relation the client may ask for with `include=` (D120). */
    public function include(TableInclude|string ...$includes): self
    {
        foreach ($includes as $include) {
            $this->includes[] = is_string($include) ? TableInclude::of($include) : clone $include;
        }

        return $this;
    }

    public function breadcrumbs(Breadcrumb ...$breadcrumbs): self
    {
        $this->breadcrumbs = array_values($breadcrumbs);

        return $this;
    }

    /**
     * D245: offer an export (`GET {endpoint}/export`). Gate it with the table's export ability,
     * which `see` never implies: `TableExport::of(ExportFormat::Csv)->can('items.export')`.
     */
    public function export(TableExport $export): self
    {
        $this->export = $export;

        return $this;
    }

    /**
     * D246: saved views of this table. Set the actor's default view with
     * {@see TableViews::defaultState()}: the table schema carries its state reduced for the
     * actor. Without views the view endpoints answer `404`.
     */
    public function views(TableViews $views): self
    {
        $this->views = $views;

        return $this;
    }

    /** The declared views (D246), if any. */
    public function viewsSpec(): ?TableViews
    {
        return $this->views;
    }

    /** The declared export, whoever asks (D245: `404` on the export endpoint when null). */
    public function exportSpec(): ?TableExport
    {
        return $this->export;
    }

    /**
     * The export the actor is sent: declared and its gate passed (authorize the table first).
     *
     * @throws InvalidPayload when the export names no gate
     */
    public function sentExport(): ?TableExport
    {
        return $this->export !== null && $this->export->isSent() ? $this->export : null;
    }

    /** The dictionary namespace of the table's own texts. */
    public function i18n(string $namespace): self
    {
        if (preg_match('/^[a-z][a-z0-9_-]*$/D', $namespace) !== 1) {
            throw new InvalidArgumentException("i18n namespace `{$namespace}` is not `^[a-z][a-z0-9_-]*$`");
        }
        $this->i18n = $namespace;

        return $this;
    }

    /**
     * Resolve every `can()` gate of the columns, filters, includes and commands for this actor.
     *
     * Call it again for another actor: each call resolves every gate anew.
     *
     * @param  Permissions|\Closure(string): bool|iterable<string>  $permissions
     */
    public function authorize(Permissions|\Closure|iterable $permissions): self
    {
        $permissions = HeldPermissions::of($permissions);
        foreach ($this->columns as $column) {
            $column->authorize($permissions);
        }
        foreach ($this->filters ?? [] as $filter) {
            $filter->gate()->authorize($permissions);
        }
        foreach ($this->includes ?? [] as $include) {
            $include->gate()->authorize($permissions);
        }
        foreach ($this->commands() as $command) {
            $command->authorize($permissions);
        }
        $this->export?->gate()->authorize($permissions);

        return $this;
    }

    /** @return list<Column> */
    public function columns(): array
    {
        return $this->columns;
    }

    /**
     * The declared commands by group, sent or not (D248 `describe-page`).
     *
     * @internal
     *
     * @return array{global: list<Command>, row: list<Command>, actions: list<Command>}
     */
    public function declaredCommands(): array
    {
        return ['global' => $this->globalButtons ?? [], 'row' => $this->rowButtons ?? [], 'actions' => $this->actions ?? []];
    }

    /** @return list<Filter> */
    public function filters(): array
    {
        return $this->filters ?? [];
    }

    public function searchSpec(): ?Search
    {
        return $this->search;
    }

    public function sortDefault(): ?string
    {
        return $this->sortDefault;
    }

    /** @return list<string> */
    public function sortAllowed(): array
    {
        return $this->sortAllowed ?? [];
    }

    public function paginationSpec(): ?Pagination
    {
        return $this->pagination;
    }

    public function isSelectable(): bool
    {
        return $this->selectable;
    }

    /** @return list<TableInclude> */
    public function includes(): array
    {
        return $this->includes ?? [];
    }

    /** @return list<Command> */
    public function commands(?CommandScope $scope = null): array
    {
        return match ($scope) {
            CommandScope::Global => $this->globalButtons ?? [],
            CommandScope::Row => $this->rowButtons ?? [],
            CommandScope::Bulk => $this->actions ?? [],
            null => [...$this->globalButtons ?? [], ...$this->rowButtons ?? [], ...$this->actions ?? []],
        };
    }

    /**
     * The keys of the row commands this actor is sent.
     *
     * @return list<string>
     */
    public function rowButtonKeys(): array
    {
        return array_values(array_map(static fn (Command $command): string => $command->key, array_filter($this->rowButtons ?? [], static fn (Command $command): bool => $command->isVisible())));
    }

    /**
     * The relations the visible `relation` columns read, in table order, for eager loading
     * (D120): a hidden column's relation is not loaded.
     *
     * @return list<string>
     */
    public function relations(): array
    {
        $relations = [];
        $pending = array_reverse($this->columns);
        while ($pending !== []) {
            $column = array_pop($pending);
            if (! $column->isShown()) {
                continue;
            }
            $relation = $column->relationName();
            if ($relation !== null && ! in_array($relation, $relations, true)) {
                $relations[] = $relation;
            }
            array_push($pending, ...array_reverse($column->children()));
        }

        return $relations;
    }

    /**
     * The order column, when rows reorder: `sortableRowsBy()` was called and the default sort
     * is that one key ascending (D93).
     */
    public function orderColumn(): ?string
    {
        return $this->orderColumn !== null && $this->sortDefault === $this->orderColumn ? $this->orderColumn : null;
    }

    /** Why `POST {endpoint}/reorder` may not reorder by `$orderColumn` for this actor, if not. */
    public function reorderProblem(string $orderColumn): ?string
    {
        if (! Validate::path($orderColumn)) {
            return "`{$orderColumn}` is not a plain sort key";
        }
        if ($this->orderColumn === null) {
            return 'the table has no sortableRows';
        }
        if ($this->orderColumn() === null) {
            return "the table's default sort is not its order column, one plain key ascending (D93)";
        }
        $handle = array_filter($this->columns, static fn (Column $column): bool => $column->type === ColumnType::DragHandle && $column->isVisible());
        if ($handle === []) {
            return 'the table has no visible drag_handle column';
        }
        if ($this->orderColumn !== $orderColumn) {
            return "the default order `{$this->orderColumn}` is not `{$orderColumn}` ascending";
        }
        if ($this->usableSortDefault() !== $orderColumn) {
            return "the default order `{$orderColumn}` is not usable for this actor (not allowed, hidden or masked)";
        }
        foreach ($this->filters ?? [] as $filter) {
            if ($filter->hasDefault()) {
                return 'a filter has a default';
            }
        }

        return null;
    }

    /**
     * The query keys a visible column does not also use, of the columns this actor is not
     * sent, and the keys of masked visible columns: neither is sorted, filtered or searched by.
     *
     * @return array{hidden: array<string, true>, masked: array<string, true>}
     */
    public function unusableKeys(): array
    {
        $visible = [];
        $hidden = [];
        $masked = [];
        foreach ($this->columns as $column) {
            $column->collectKeys($visible, $hidden);
            if ($column->isShown()) {
                foreach ([$column, ...$column->cellColumns()] as $cell) {
                    if ($cell->isMasked()) {
                        foreach ($cell->keys() as $key) {
                            $masked[$key] = true;
                        }
                    }
                }
            }
        }

        return ['hidden' => array_diff_key($hidden, $visible), 'masked' => $masked];
    }

    /** The default sort when this actor may use it: every key allowed or not hidden or masked. */
    public function usableSortDefault(): ?string
    {
        return $this->queryScope()->sortDefault;
    }

    /**
     * What a query may apply for this actor: filters, sort and search keys that are neither a
     * hidden nor a masked column's, the includes offered. Gates not resolved count as hidden.
     *
     * @internal read by {@see TableQuery}
     */
    public function queryScope(): QueryScope
    {
        $visible = [];
        $hidden = [];
        $labels = [];
        foreach ($this->columns as $column) {
            $column->collectKeys($visible, $hidden);
            if ($column->isShown()) {
                foreach ([$column, ...$column->cellColumns()] as $cell) {
                    $labels[$cell->name] ??= $cell->titleText() ?? $cell->name;
                }
            }
        }
        ['hidden' => $hiddenKeys, 'masked' => $masked] = $this->unusableKeys();
        $unusable = $hiddenKeys + $masked;
        // A relation key of a hidden or masked column (`brand.name` of `brand`) is unusable too.
        $usable = static fn (string $key): bool => ! isset($unusable[$key]) && ! isset($unusable[explode('.', $key, 2)[0]]);
        $filters = [];
        foreach ($this->filters ?? [] as $filter) {
            if ($filter->isVisible() && ! $filter->isSecretName() && $usable($filter->name) && ! isset($filters[$filter->name]) && $filter->problem() === null) {
                $filters[$filter->name] = $filter;
            }
        }
        $sortAllowed = array_values(array_filter($this->sortAllowed ?? [], static fn (string $key): bool => $usable($key) && Validate::path($key)));
        $search = null;
        $strict = false;
        if ($this->search !== null && $this->search->isEnabled()) {
            $search = array_values(array_filter($this->search->allowlisted(), static fn (string $key): bool => $usable($key) && Validate::path($key)));
            $strict = $this->search->isStrictToggle();
        }
        $includes = [];
        foreach ($this->includes ?? [] as $include) {
            if ($include->isVisible()) {
                $includes[] = $include->name;
            }
        }
        $scope = static fn (?string $default): QueryScope => new QueryScope($labels, $visible, $masked, $unusable, array_values($filters), $sortAllowed, $default, $search, $strict, $includes);
        $default = $this->sortDefault !== null && $scope(null)->sortUsable($this->sortDefault) ? $this->sortDefault : null;

        return $scope($default);
    }

    /**
     * The filter an options call of `$name` serves: an async filter the actor may apply; null
     * answers 404.
     */
    public function optionsFilter(string $name): ?Filter
    {
        foreach ($this->queryScope()->filters as $filter) {
            if ($filter->optionsName() === $name) {
                return $filter;
            }
        }

        return null;
    }

    /**
     * `$data` as it may be sent with this table to this actor: cells only of sent columns, quick
     * filters only for a filter the cell's column decorates and the table sends (D90), buttons
     * and links only of sent row commands, confirms only of sent row commands that confirm and
     * still read the same unmasked cells (D96), no meta sort, filter or search key of a hidden
     * column, ignored entries naming a hidden key reported as `unknown` (Q13), and `included`
     * exactly for the names the query applied and offered to the actor (D120).
     *
     * @throws InvalidPayload when the data would reveal a masked column: a cell of a masked
     *                        column its mask cannot produce, a meta sort, filter or search by it;
     *                        or when `included` does not answer the applied includes
     * @throws UnresolvedPermission
     */
    public function visibleData(TableData $data): TableData
    {
        $sent = $this->sent();
        $this->checkSent($sent);
        $quick = $this->quickFilters($sent);
        $rows = [];
        foreach ($data->rows as $row) {
            $cells = [];
            foreach ($row->cells as $name => $cell) {
                if (! isset($sent->cellNames[$name])) {
                    continue;
                }
                $filter = $cell->quickFilterValue();
                if ($filter !== null && (! isset($quick["{$name}:{$filter['name']}"]) || ! $this->filterAccepts($filter['name'], $filter['value']))) {
                    $cell = $cell->withoutQuickFilter();
                }
                // D113: a masked cell is `{v: null}` or a text its column's mask can produce.
                if (isset($sent->masked[$name]) && ! $cell->isNull() && ! (isset($sent->masks[$name]) && $cell->fitsMask($sent->masks[$name]))) {
                    throw new InvalidPayload("table `{$this->id}`: the cell of masked column `{$name}` is not masked by its mask");
                }
                $cells[$name] = $cell;
            }
            $buttons = $row->buttons === null ? null : array_values(array_filter($row->buttons, static fn (string $key): bool => isset($sent->rowCommands[$key])));
            $links = $row->links === null ? null : array_filter($row->links, static fn (string $key): bool => isset($sent->rowLinks[$key]), ARRAY_FILTER_USE_KEY);
            $confirms = null;
            if ($row->confirms !== null) {
                $confirms = [];
                foreach ($row->confirms as $key => $confirm) {
                    $source = $row->confirmSource($key);
                    $fresh = $source === null || array_all($source['cells'], static fn (string $text, string $column): bool => ! isset($sent->masked[$column])
                        && isset($cells[$column]) && ! $cells[$column]->isMasked() && $cells[$column]->displayText() === $text);
                    if (isset($sent->rowCommands[$key]) && $this->rowConfirms($key) && ($buttons === null || in_array($key, $buttons, true)) && $fresh) {
                        $confirms[$key] = $confirm;
                    }
                }
            }
            $rows[] = $row->narrowed($cells, $buttons, $links, $confirms);
        }

        $meta = clone $data->meta;
        $sort = $meta->sort === '' ? [] : array_map(static fn (string $part): string => ltrim(trim($part), '-'), explode(',', $meta->sort));
        foreach ([...$sort, ...array_keys($meta->filters), ...array_map(strval(...), array_keys($meta->search->fields))] as $key) {
            if ($sent->masks((string) $key)) {
                throw new InvalidPayload("table `{$this->id}`: meta sorts, filters or searches by masked column `{$key}`");
            }
        }
        if (array_any($sort, $sent->hides(...))) {
            $meta->sort('');
        }
        $meta->filters(array_filter($meta->filters, static fn (string $name): bool => ! $sent->hides($name) && ! isset($sent->hiddenFilters[$name]), ARRAY_FILTER_USE_KEY));
        $meta->search(new SearchState($meta->search->term, array_filter($meta->search->fields, static fn (string $key): bool => ! $sent->hides($key), ARRAY_FILTER_USE_KEY), $meta->search->strict));
        // A dropped parameter naming a hidden column or filter reads as one that does not exist
        // (Q13). `disabled` does not depend on the key, so it stays.
        $ignored = [];
        foreach ($meta->ignored as $entry) {
            if ($entry->reason !== IgnoreReason::Disabled && $entry->param !== 'include') {
                $filter = preg_match('/^filter\[([^\]]*)\]/', $entry->param, $match) === 1 ? $match[1] : null;
                $hiddenFilter = $filter !== null && isset($sent->hiddenFilters[$filter]) && ! isset($sent->visibleKeys[$filter]);
                if ($hiddenFilter || array_any(self::ignoredKeys($entry), $sent->hides(...))) {
                    $entry = $entry->withReason(IgnoreReason::Unknown);
                }
            }
            $ignored[] = $entry;
        }
        $meta->ignored($ignored);

        // D120: `included` answers exactly the names the query applied; only offered names go out.
        $applied = $data->meta->appliedIncludes ?? [];
        $answered = array_map(strval(...), array_keys($data->included ?? []));
        foreach ($answered as $name) {
            if (! in_array($name, $applied, true)) {
                throw new InvalidPayload("table `{$this->id}`: included `{$name}` was not applied by the query (D120)");
            }
        }
        foreach ($applied as $name) {
            if (in_array($name, $sent->includes, true) && ! in_array($name, $answered, true)) {
                throw new InvalidPayload("table `{$this->id}`: the query applied include `{$name}`, which has no `included` entry (D120)");
            }
        }
        $included = $data->included === null ? null : array_filter($data->included, static fn (string $name): bool => in_array($name, $sent->includes, true), ARRAY_FILTER_USE_KEY);

        return $data->narrowed($rows, $meta, $included);
    }

    /**
     * D96: reword the confirmation of row command `$command` for `$row`. `$confirm` gets
     * {@see RowNames}: the row's key and the display text of its sent, unmasked cells; it returns
     * the text or dialog, or null to keep the command's own. Nothing is added for a command this
     * table does not send as a row command, or one that shows no confirmation. The text is
     * plain; anything the closure takes from elsewhere is the application's to keep out.
     *
     * @param  \Closure(RowNames): (Confirm|string|null)  $confirm
     *
     * @throws InvalidPayload for a blank text, `Confirm::off()`, or more than 50 confirms
     * @throws UnresolvedPermission
     */
    public function rowConfirm(Row $row, string $command, \Closure $confirm): Row
    {
        $sent = $this->sent();
        $this->checkSent($sent);
        if (! isset($sent->rowCommands[$command]) || ! $this->rowConfirms($command)) {
            return $row;
        }
        $cells = array_filter($row->cells, static fn (Cell $cell, string $name): bool => isset($sent->cellNames[$name]) && ! isset($sent->masked[$name]) && ! $cell->isMasked(), ARRAY_FILTER_USE_BOTH);
        $names = new RowNames($row->key, $cells);
        $entry = $confirm($names);
        if ($entry === null) {
            return $row;
        }
        $entry = is_string($entry) ? Confirm::text($entry) : $entry;

        return $row->withConfirm($command, $entry, $names->sources());
    }

    /**
     * The link of a relation counter or many relation to this related page's table, filtered
     * by one record (D90 item 4): `page?filter[<filter>]=<key>` (`filter[<filter>][]=` for a
     * list filter), plus a blank `filter[<name>]=` for every other sent filter with a default.
     * Call it on the related page's table as authorized for the actor, and only when the actor
     * may open that page. Null when `$page` is not a plain local path, the filter is not sent,
     * is a range or boolean filter, or `$key` is not a valid value of it.
     *
     * @throws UnresolvedPermission
     */
    public function relatedHref(string $page, string $filter, int|string $key): ?string
    {
        $sent = $this->sent();
        if (! Href::isLocal($page) || strpbrk($page, '?#') !== false) {
            return null;
        }
        $target = null;
        foreach ($this->filters ?? [] as $declared) {
            if ($declared->name === $filter && isset($sent->filters[$filter]) && $declared->isVisible()) {
                $target = $declared;
                break;
            }
        }
        if ($target === null || ! $target->takesOneValue() || ! TableQuery::accepts($target, (string) $key)) {
            return null;
        }
        $encode = Href::encodeUriComponent(...);
        $list = $target->takesList() ? '%5B%5D' : '';
        $query = ['filter%5B'.$encode($filter).'%5D'.$list.'='.$encode((string) $key)];
        foreach ($this->filters ?? [] as $other) {
            if ($other->name !== $filter && $other->hasDefault() && isset($sent->filters[$other->name])) {
                $query[] = 'filter%5B'.$encode($other->name).'%5D=';
            }
        }

        $href = $page.'?'.implode('&', array_unique($query));

        return Href::isLocal($href) ? $href : null;
    }

    /**
     * The bulk action `$key` whose gate passes, the target of `POST {endpoint}/actions/{key}`:
     * null for an unknown key or a gated one the actor fails (a `404`). The Laravel `Calls::run()`
     * takes the table as declared, so an actor without the action's ability gets the handler's
     * `403`.
     *
     * @throws UnresolvedPermission
     */
    public function bulkAction(string $key): ?Command
    {
        foreach ($this->actions ?? [] as $command) {
            if ($command->key === $key && $command->gate()->check()) {
                return $command;
            }
        }

        return null;
    }

    /**
     * The command `POST {endpoint}/buttons/{key}` runs (D39): with a `rowKey` in the body, the
     * row `action` of the key sent to the actor, else its global `action`; without one, the
     * global `action`, else {@see ButtonRefusal::RowKeyMissing} when only a row `action` has
     * the key. {@see ButtonRefusal::NotFound} for a key no `action` has, or a gated one the actor
     * fails. The Laravel reader takes the table as declared, so an actor without the
     * command's ability gets the handler's `403` after the row's scope (`404`).
     *
     * @throws UnresolvedPermission
     */
    public function buttonCall(string $key, bool $withRowKey): ButtonCall|ButtonRefusal
    {
        $row = self::action($this->rowButtons ?? [], $key);
        $global = self::action($this->globalButtons ?? [], $key);

        return match (true) {
            $row !== null && $withRowKey => ButtonCall::row($row),
            $global !== null => ButtonCall::global($global),
            $row !== null => ButtonRefusal::RowKeyMissing,
            default => ButtonRefusal::NotFound,
        };
    }

    /**
     * @param  list<Command>  $commands
     *
     * @throws UnresolvedPermission
     */
    private static function action(array $commands, string $key): ?Command
    {
        foreach ($commands as $command) {
            if ($command->key === $key && $command->kind === CommandKind::Action && $command->gate()->check()) {
                return $command;
            }
        }

        return null;
    }

    /** Whether the table declares any bulk action, whoever asks (run polls answer `404` without one). */
    public function hasBulkActions(): bool
    {
        return ($this->actions ?? []) !== [];
    }

    /**
     * The column `$name` when the actor may ask to reveal it: sent, masked and `revealable`
     * (a stack child included). Any other name has no reveal target (`404`); the reveal right
     * itself is still the handler's check (`403`).
     *
     * @throws UnresolvedPermission
     */
    public function revealableColumn(string $name): ?Column
    {
        $sent = $this->sent();
        foreach ($this->columns as $column) {
            foreach ($column->isShown() ? $column->cellColumns() : [] as $cell) {
                if ($cell->name === $name && $cell->isRevealable() && isset($sent->masked[$name])) {
                    return $cell;
                }
            }
        }

        return null;
    }

    /**
     * Whether the table has a selection target (`{endpoint}/selection`) for this actor: it is
     * selectable, or it sends a bulk action.
     */
    public function hasSelection(): bool
    {
        return $this->selectable || array_any($this->actions ?? [], static fn (Command $command): bool => $command->isVisible());
    }

    /**
     * The search keys this actor's general `search=` term may look in: the declared `fields`,
     * `exact` fields and relation keys that are neither a hidden nor a masked column's. Search
     * only these; a hidden field turns the term into an oracle on hidden values.
     *
     * @return list<string>
     */
    public function searchKeys(): array
    {
        if ($this->search === null || ! $this->search->isEnabled()) {
            return [];
        }
        $scope = $this->queryScope();
        $keys = [...$this->search->searchedFields(), ...$this->search->exactFields()];
        foreach ($this->search->relations() as $relation) {
            array_push($keys, ...$relation->keys());
        }

        return array_values(array_unique(array_filter($keys, static fn (string $key): bool => ! $scope->unusable($key))));
    }

    /**
     * The payload this actor is sent.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidPayload when the table breaks a rule of the spec or a secure default
     * @throws UnresolvedPermission when a `can()` gate is unresolved
     */
    public function toArray(): array
    {
        $sent = $this->sent();
        $this->checkSent($sent);
        // A key under a hidden relation (`brand.title` of a hidden `brand`) goes with it.
        $hides = static fn (string $key): bool => isset($sent->hiddenKeys[$key]) || isset($sent->hiddenKeys[explode('.', $key)[0]]);

        $sort = null;
        if ($this->sortAllowed !== null) {
            $default = $this->sortDefault;
            if ($default !== null) {
                foreach (explode(',', $default) as $part) {
                    if ($hides(ltrim($part, '-'))) {
                        $default = null;
                        break;
                    }
                }
            }
            $allowed = array_values(array_filter($this->sortAllowed, static fn (string $key): bool => ! $hides($key)));
            $this->checkSort($sent, $allowed, $default);
            $sort = $default === null ? ['allowed' => $allowed] : ['allowed' => $allowed, 'default' => $default];
        } else {
            $this->checkSort($sent, [], null);
        }
        $search = $this->search?->toWire($hides);
        if ($this->search !== null) {
            $this->checkSearch($sent, $this->search, $hides);
        }

        $quick = $this->quickFilters($sent);
        $columns = [];
        foreach ($this->columns as $column) {
            if ($column->isSent()) {
                $columns[] = $column->toWire($sent->cells, $sent->filters, $quick);
            }
        }
        $filters = null;
        if ($this->filters !== null) {
            $wire = [];
            foreach ($this->filters as $filter) {
                if (isset($sent->filters[$filter->name]) && $filter->isVisible()) {
                    $wire[] = $filter->toWire($sent->filters);
                }
            }
            // When every filter is hidden the key is left out, so an empty list does not tell
            // that some exist.
            $filters = $this->filters === [] || $wire !== [] ? $wire : null;
        }
        $buttons = array_filter([
            'global' => $this->wireCommands($this->globalButtons),
            'row' => $this->wireCommands($this->rowButtons),
        ], static fn (mixed $value): bool => $value !== null);
        $orderColumn = $this->orderColumn();
        $export = $this->sentExport();
        if ($export !== null) {
            // D245: a column the file could not carry safely fails the render, not the download.
            ExportFile::columns($this);
        }

        $payload = array_filter([
            '$v' => Spec::SCHEMA_VERSION,
            'kind' => 'table',
            'id' => $this->id,
            'title' => $this->title,
            'endpoint' => $this->endpoint,
            'can' => $this->can === [] ? null : (object) $this->can,
            'columns' => $columns,
            'filters' => $filters,
            'search' => $search,
            'sort' => $sort,
            'pagination' => $this->pagination?->toArray(),
            'buttons' => $this->globalButtons === null && $this->rowButtons === null ? null : (object) $buttons,
            'actions' => $this->wireCommands($this->actions),
            'selectable' => $this->selectable ? true : null,
            // D93: rows reorder only in the default order this actor gets.
            'sortableRows' => $orderColumn !== null && $this->usableSortDefault() === $orderColumn ? true : null,
            'includes' => $sent->includes === [] ? null : $sent->includes,
            'breadcrumbs' => $this->breadcrumbs === null ? null : array_map(static fn (Breadcrumb $crumb): array => $crumb->toArray(), $this->breadcrumbs),
            'i18n' => $this->i18n,
            // D245: absent, not disabled, for an actor without the export ability.
            'export' => $export?->toArray(),
            'views' => $this->views === null ? null : ($this->views->toArray($this) ?: new \stdClass),
        ], static fn (mixed $value): bool => $value !== null);

        $problems = Lint::problems('table', CanonicalJson::decode(CanonicalJson::encode($payload)));
        if ($problems !== []) {
            throw new InvalidPayload("table `{$this->id}`: {$problems[0]}");
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function __clone()
    {
        $this->columns = array_map(static fn (Column $column): Column => clone $column, $this->columns);
        $this->views = $this->views === null ? null : clone $this->views;
        $this->globalButtons = self::cloneCommands($this->globalButtons);
        $this->rowButtons = self::cloneCommands($this->rowButtons);
        $this->actions = self::cloneCommands($this->actions);
        $this->filters = $this->filters === null ? null : array_map(static fn (Filter $filter): Filter => clone $filter, $this->filters);
        $this->includes = $this->includes === null ? null : array_map(static fn (TableInclude $include): TableInclude => clone $include, $this->includes);
        if ($this->search !== null) {
            $this->search = clone $this->search;
        }
        if ($this->export !== null) {
            $this->export = clone $this->export;
        }
    }

    /**
     * @param  list<Command>|null  $commands
     * @return list<Command>|null
     */
    private static function cloneCommands(?array $commands): ?array
    {
        return $commands === null ? null : array_map(static fn (Command $command): Command => clone $command, $commands);
    }

    private function sent(): TableSent
    {
        $sent = new TableSent;
        $visibleKeys = [];
        $hiddenKeys = [];
        foreach ($this->columns as $column) {
            // Every gate, stack children included, is checked: an unresolved one throws.
            if ($column->isSent()) {
                $sent->columns++;
                $sent->cells[$column->name] = true;
                foreach ($column->cellColumns() as $cell) {
                    $sent->cells[$cell->name] = true;
                    $sent->cellNames[$cell->name] = true;
                    if ($cell->isMasked()) {
                        $sent->masked[$cell->name] = true;
                        foreach ($cell->keys() as $key) {
                            $sent->maskedKeys[$key] = true;
                        }
                        $mask = $cell->mask();
                        if ($mask !== null) {
                            $sent->masks[$cell->name] = $mask;
                        }
                    }
                }
            }
            $column->collectKeys($visibleKeys, $hiddenKeys);
        }
        $sent->hiddenKeys = array_diff_key($hiddenKeys, $visibleKeys);
        $sent->visibleKeys = $visibleKeys;
        $encode = Href::encodeUriComponent(...);
        foreach ($this->filters ?? [] as $filter) {
            if ($filter->gate()->check() && ! isset($sent->hiddenKeys[$filter->name])) {
                $sent->filters[$filter->name] = true;
                if ($filter->optionsName() !== null) {
                    $sent->targets[] = 'options/'.$encode($filter->optionsName());
                }
            } else {
                $sent->hiddenFilters[$filter->name] = true;
            }
        }
        $sent->hiddenFilters = array_diff_key($sent->hiddenFilters, $sent->filters);
        foreach ($this->rowButtons ?? [] as $command) {
            if ($command->gate()->check()) {
                $sent->rowCommands[$command->key] = true;
                if ($command->kind === CommandKind::Link) {
                    $sent->rowLinks[$command->key] = true;
                }
            }
        }
        foreach ([...$this->globalButtons ?? [], ...$this->rowButtons ?? []] as $command) {
            if ($command->gate()->check() && $command->kind === CommandKind::Action) {
                $sent->targets[] = 'buttons/'.$encode($command->key);
            }
        }
        $bulk = false;
        foreach ($this->actions ?? [] as $command) {
            if ($command->gate()->check()) {
                $bulk = true;
                $sent->targets[] = 'actions/'.$encode($command->key);
            }
        }
        if ($bulk || $this->selectable) {
            $sent->targets[] = 'selection';
        }
        if ($this->orderColumn() !== null) {
            $sent->targets[] = 'reorder';
        }
        foreach ($this->columns as $column) {
            foreach ($column->isShown() ? $column->cellColumns() : [] as $cell) {
                if ($cell->isRevealable() && isset($sent->masked[$cell->name])) {
                    $sent->targets[] = 'reveal';
                    break 2;
                }
            }
        }
        foreach ($this->includes ?? [] as $include) {
            if ($include->gate()->check()) {
                $sent->includes[] = $include->name;
            }
        }

        return $sent;
    }

    private function checkSent(TableSent $sent): void
    {
        $id = $this->id;
        foreach (['buttons.global' => $this->globalButtons, 'buttons.row' => $this->rowButtons, 'actions' => $this->actions] as $list => $commands) {
            $keys = [];
            foreach ($commands ?? [] as $command) {
                if (! $command->isVisible()) {
                    continue;
                }
                if (isset($keys[$command->key])) {
                    throw new InvalidPayload("table `{$id}`: command key `{$command->key}` is listed twice in {$list} (D39)");
                }
                $keys[$command->key] = true;
            }
        }
        if ($sent->columns === 0) {
            throw new InvalidPayload("table `{$id}` has no visible column; columns needs at least one");
        }
        if ($this->includes !== null) {
            if ($this->includes === []) {
                throw new InvalidPayload("table `{$id}`: includes is empty (D120)");
            }
            $names = array_map(static fn (TableInclude $include): string => $include->name, $this->includes);
            if (count(array_unique($names)) !== count($names)) {
                throw new InvalidPayload("table `{$id}`: an include is listed twice (D120)");
            }
            if (count($sent->includes) > TableInclude::MAX) {
                throw new InvalidPayload("table `{$id}` offers more than ".TableInclude::MAX.' includes to one actor (D120)');
            }
        }
        // D90 item 2, D112 item 9: a cell name names one column, visible or not, stack children
        // included, so a hidden column's cell cannot ride on a visible child of the same name.
        $names = [];
        $pending = $this->columns;
        while ($pending !== []) {
            $column = array_pop($pending);
            // A stack's own name counts too, so no column's cell can ride on a stack's name.
            if (isset($names[$column->name])) {
                throw new InvalidPayload("table `{$id}`: column name `{$column->name}` is used twice (cell names are unique, stacks and their children included)");
            }
            $names[$column->name] = true;
            array_push($pending, ...$column->children());
        }
        // D25: every target computed from the endpoint is a same-origin target.
        foreach ($sent->targets as $suffix) {
            $problem = Href::targetProblem($this->endpoint, $suffix);
            if ($problem !== null) {
                throw new InvalidPayload("table `{$id}`: {$problem}");
            }
        }
        $seen = [];
        foreach ($this->filters ?? [] as $filter) {
            if (! isset($sent->filters[$filter->name]) || ! $filter->isVisible()) {
                continue;
            }
            if (isset($seen[$filter->name])) {
                throw new InvalidPayload("table `{$id}`: filter `{$filter->name}` is declared twice (filter names must be unique)");
            }
            $seen[$filter->name] = true;
            if (isset($sent->masked[$filter->name])) {
                throw new InvalidPayload("table `{$id}`: masked column `{$filter->name}` cannot have a filter");
            }
        }
        if ($this->search !== null) {
            $this->checkEngine($this->search);
        }
    }

    /** @param list<string> $allowed */
    private function checkSort(TableSent $sent, array $allowed, ?string $default): void
    {
        $keys = $allowed;
        foreach ($default === null ? [] : explode(',', $default) as $part) {
            $keys[] = ltrim($part, '-');
        }
        foreach ($this->columns as $column) {
            foreach ($column->isShown() ? [$column, ...$column->cellColumns()] : [] as $one) {
                if ($one->sortKey() !== null) {
                    $keys[] = $one->sortKey();
                }
            }
        }
        foreach ($keys as $key) {
            if (isset($sent->masked[$key]) || isset($sent->masked[explode('.', $key)[0]])) {
                throw new InvalidPayload("table `{$this->id}`: masked column `{$key}` is in sort or search");
            }
            if (SecretName::looks($key) && ! $this->clearedKey($key)) {
                throw new InvalidPayload("table `{$this->id}`: ".SecretName::refused('sort key', $key));
            }
        }
    }

    /** @param callable(string): bool $hides */
    private function checkSearch(TableSent $sent, Search $search, callable $hides): void
    {
        $relationKeys = [];
        foreach ($search->relations() as $relation) {
            $relationKeys[] = $relation->path;
        }
        foreach ([...$search->searchedFields(), ...$search->exactFields(), ...$search->allowlisted(), ...$relationKeys] as $key) {
            if (! $hides($key) && (isset($sent->masked[$key]) || isset($sent->masked[explode('.', $key)[0]]))) {
                throw new InvalidPayload("table `{$this->id}`: masked column `{$key}` is in sort or search");
            }
        }
        foreach ($search->allKeys() as $key) {
            if (! $hides($key) && SecretName::looks($key) && ! $this->clearedKey($key)) {
                throw new InvalidPayload("table `{$this->id}`: ".SecretName::refused('search key', $key));
            }
        }
    }

    /**
     * D124 item 4: an engine indexes only what every actor of the table may search. Every
     * searched field and relation path names a declared column that is never gated (itself or
     * through its stack), masked, revealable, sensitive or derived from sensitive columns.
     */
    private function checkEngine(Search $search): void
    {
        if (! $search->isEngine()) {
            return;
        }
        $columns = [];
        $pending = array_map(static fn (Column $column): array => [$column, false], $this->columns);
        while ($pending !== []) {
            [$column, $inherited] = array_pop($pending);
            $gated = $inherited || $column->gate()->isConditional();
            foreach ($column->children() as $child) {
                $pending[] = [$child, $gated];
            }
            $columns[] = [$column, $gated];
        }
        $names = [...$search->searchedFields(), ...array_map(static fn (SearchRelation $relation): string => $relation->path, $search->relations())];
        foreach ($names as $name) {
            $named = array_values(array_filter($columns, static fn (array $entry): bool => $entry[0]->name === $name));
            $why = $named === [] ? 'is not a column of the table' : null;
            foreach ($named as [$column, $gated]) {
                $why ??= match (true) {
                    $gated => 'is gated (can or visibleIf)',
                    $column->isMasked() || $column->isRevealable() => 'is masked',
                    $column->isSensitive() => 'is sensitive',
                    $column->sensitiveSources() !== [] => 'is derived from sensitive columns',
                    default => null,
                };
            }
            if ($why !== null) {
                throw new InvalidPayload("table `{$this->id}`: engine search over `{$name}`, which {$why}: an engine indexes only what every actor of the table may search");
            }
        }
    }

    /** A key cleared of looking secret: a column of that name not secret, or `notSecret()` sort key. */
    private function clearedKey(string $key): bool
    {
        foreach ($this->columns as $column) {
            foreach ([$column, ...$column->cellColumns()] as $one) {
                if (($one->name === $key && ! $one->isSecretName()) || ($one->isNotSecret() && $one->sortKey() === $key)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The `column:filter` quick filters kept: the filter is sent and takes one value, the column
     * is not masked.
     *
     * @return array<string, true>
     */
    private function quickFilters(TableSent $sent): array
    {
        $byName = [];
        foreach ($this->filters ?? [] as $filter) {
            if (isset($sent->filters[$filter->name]) && $filter->isVisible()) {
                $byName[$filter->name] ??= $filter;
            }
        }
        $pairs = [];
        $walk = static function (Column $column) use (&$walk, &$pairs, $sent, $byName): void {
            foreach ($column->children() as $child) {
                if ($child->isShown()) {
                    $walk($child);
                }
            }
            if ($column->isMasked()) {
                return;
            }
            foreach ($column->decorations() as $decoration) {
                $filter = $decoration->data['filter'] ?? null;
                if ($decoration->kind === 'quick_filter' && $filter !== null && isset($sent->filters[$filter]) && ($byName[$filter] ?? null)?->takesOneValue() === true) {
                    $pairs["{$column->name}:{$filter}"] = true;
                }
            }
        };
        foreach ($this->columns as $column) {
            if ($column->isShown()) {
                $walk($column);
            }
        }

        return $pairs;
    }

    /**
     * @param  list<Command>|null  $commands
     * @return list<array<string, mixed>>|null
     */
    private function wireCommands(?array $commands): ?array
    {
        if ($commands === null) {
            return null;
        }
        $wire = [];
        foreach ($commands as $command) {
            $problem = $command->problem();
            if ($problem !== null) {
                throw new InvalidPayload("table `{$this->id}`: {$problem}");
            }
            if ($command->gate()->check()) {
                $wire[] = $command->toWire();
            }
        }

        return $wire;
    }

    /** Whether row command `$command` shows a confirmation (D96 item 2). */
    private function rowConfirms(string $command): bool
    {
        foreach ($this->rowButtons ?? [] as $row) {
            if ($row->key === $command) {
                return $row->confirms();
            }
        }

        return false;
    }

    /** Whether the declared filter `$name` takes `$value` (a `cell.filter` value, D90 item 5). */
    private function filterAccepts(string $name, int|string $value): bool
    {
        foreach ($this->filters ?? [] as $declared) {
            if ($declared->name === $name && $declared->isVisible()) {
                return TableQuery::accepts($declared, (string) $value);
            }
        }

        return false;
    }

    /**
     * The keys an ignored parameter names: the parameter, its bracketed key, the parts of a
     * `sort` value.
     *
     * @return list<string>
     */
    private static function ignoredKeys(IgnoredParam $ignored): array
    {
        $keys = [$ignored->param];
        if (preg_match('/^[^\[]*\[([^\]]*)\]/', $ignored->param, $match) === 1) {
            $keys[] = $match[1];
        }
        if ($ignored->param === 'sort' && $ignored->value !== null) {
            foreach (explode(',', $ignored->value) as $part) {
                $keys[] = ltrim(trim($part), '-');
            }
        }

        return $keys;
    }
}
