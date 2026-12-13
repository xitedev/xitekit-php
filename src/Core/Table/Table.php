<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;
use JsonSerializable;
use Xite\Xitekit\Core\Access\HeldPermissions;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\Breadcrumb;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Lint\Lint;
use Xite\Xitekit\Core\SecretName;
use Xite\Xitekit\Core\Spec;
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

    /** The sort keys the client may ask for and the default sort expression (`-created_at,id`). */
    public function sort(?string $default, string ...$allowed): self
    {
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
    public function sortableRowsBy(string $orderColumn): self
    {
        $this->orderColumn = Check::path($orderColumn, 'order column');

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
            $command->gate()->authorize($permissions);
        }

        return $this;
    }

    /** @return list<Column> */
    public function columns(): array
    {
        return $this->columns;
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
        if ($this->sortDefault === null) {
            return null;
        }
        ['hidden' => $hidden, 'masked' => $masked] = $this->unusableKeys();
        $allowed = array_filter($this->sortAllowed ?? [], static fn (string $key): bool => ! isset($hidden[$key]) && ! isset($masked[$key]));
        foreach (explode(',', $this->sortDefault) as $part) {
            $key = ltrim($part, '-');
            if (! in_array($key, $allowed, true) && (isset($hidden[$key]) || isset($masked[$key]))) {
                return null;
            }
        }

        return $this->sortDefault;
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
        $this->globalButtons = self::cloneCommands($this->globalButtons);
        $this->rowButtons = self::cloneCommands($this->rowButtons);
        $this->actions = self::cloneCommands($this->actions);
        $this->filters = $this->filters === null ? null : array_map(static fn (Filter $filter): Filter => clone $filter, $this->filters);
        $this->includes = $this->includes === null ? null : array_map(static fn (TableInclude $include): TableInclude => clone $include, $this->includes);
        if ($this->search !== null) {
            $this->search = clone $this->search;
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
                    if ($cell->isMasked()) {
                        $sent->masked[$cell->name] = true;
                    }
                }
            }
            $column->collectKeys($visibleKeys, $hiddenKeys);
        }
        $sent->hiddenKeys = array_diff_key($hiddenKeys, $visibleKeys);
        $encode = Href::encodeUriComponent(...);
        foreach ($this->filters ?? [] as $filter) {
            if ($filter->gate()->check() && ! isset($sent->hiddenKeys[$filter->name])) {
                $sent->filters[$filter->name] = true;
                if ($filter->optionsName() !== null) {
                    $sent->targets[] = 'options/'.$encode($filter->optionsName());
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
            if ($column->children() === []) {
                if (isset($names[$column->name])) {
                    throw new InvalidPayload("table `{$id}`: column name `{$column->name}` is used twice (cell names are unique, stack children included)");
                }
                $names[$column->name] = true;
            }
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
            if ($command->gate()->check()) {
                $wire[] = $command->toWire();
            }
        }

        return $wire;
    }
}
