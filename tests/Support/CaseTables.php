<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use ArrayObject;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use LogicException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\Access\Scope;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\Media;
use Xite\Xitekit\Core\Money\Money;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Core\Phone;
use Xite\Xitekit\Core\Table\AuditEntry;
use Xite\Xitekit\Core\Table\Cell;
use Xite\Xitekit\Core\Table\CellItem;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Command;
use Xite\Xitekit\Core\Table\ExportDelimiter;
use Xite\Xitekit\Core\Table\ExportFormat;
use Xite\Xitekit\Core\Table\Filter;
use Xite\Xitekit\Core\Table\FilterInput;
use Xite\Xitekit\Core\Table\FilterInputKind;
use Xite\Xitekit\Core\Table\FilterStrategy;
use Xite\Xitekit\Core\Table\Included;
use Xite\Xitekit\Core\Table\OrderKey;
use Xite\Xitekit\Core\Table\Pagination;
use Xite\Xitekit\Core\Table\RelatedRow;
use Xite\Xitekit\Core\Table\ReorderRequest;
use Xite\Xitekit\Core\Table\Row;
use Xite\Xitekit\Core\Table\RowNames;
use Xite\Xitekit\Core\Table\RunId;
use Xite\Xitekit\Core\Table\RunProgress;
use Xite\Xitekit\Core\Table\RunStarted;
use Xite\Xitekit\Core\Table\Search;
use Xite\Xitekit\Core\Table\SearchMode;
use Xite\Xitekit\Core\Table\SearchNormalizer;
use Xite\Xitekit\Core\Table\SelectedRows;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableData;
use Xite\Xitekit\Core\Table\TableExport;
use Xite\Xitekit\Core\Table\TableInclude;
use Xite\Xitekit\Core\Table\TableQuery;
use Xite\Xitekit\Core\Table\TableViews;
use Xite\Xitekit\Core\Table\TextFormat;
use Xite\Xitekit\Laravel\Answers;
use Xite\Xitekit\Laravel\BuilderScope;
use Xite\Xitekit\Laravel\Calls;
use Xite\Xitekit\Laravel\Client;
use Xite\Xitekit\Laravel\EngineSearch;
use Xite\Xitekit\Laravel\Export;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\InvalidTableQuery;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\Records;
use Xite\Xitekit\Laravel\Runs;
use Xite\Xitekit\Laravel\SignedMedia;
use Xite\Xitekit\Laravel\Tables;
use Xite\Xitekit\Laravel\Views;
use Xite\Xitekit\Laravel\Views\DatabaseViewStore;
use Xite\Xitekit\Laravel\Views\ViewOwner;
use Xite\Xitekit\Testing\Cases\CaseActor;
use Xite\Xitekit\Testing\Cases\MalformedCase;
use Xite\Xitekit\Testing\Cases\ResourceCase;

/**
 * The table cases of the workbench (subject `table`): the case's `input.table` on xitekit's
 * `Table`, authorized for the signed-in actor, its rows read inside the case scope and answered
 * through `Tables::query()`, `Table::rowConfirm()`, `Table::visibleData()` and `Pages::render()`,
 * as in an application. Sorting, filtering and searching run in memory over the scoped rows, as
 * the reference demo does: the adapter has no query builder of its own.
 *
 * Controls (`$control`): `unmasked` sends sensitive columns in clear, `no-see` drops every
 * `see` gate, `searches-masked` searches the declared fields whatever the actor sees,
 * `sorts-masked` sorts by a masked column past the query, `no-query-errors` renders a visit
 * without its query errors, `drops-invalid` answers a JSON call with invalid filters dropped, `grants-cors` grants the request's origin on the selection call.
 *
 * Signed media cells (D210): `cells-unsigned` sends the endpoint URL with a dead `?expires=0`,
 * `rows-stored` lets the table answers be stored privately.
 */
final readonly class CaseTables
{
    /** @var ArrayObject<string, RunProgress> every run of the workbench by id, for the `runs-unbound` control */
    private ArrayObject $everyonesRuns;

    public function __construct(private CaseApp $app, private ResourceCase $case, private ?string $control)
    {
        $this->everyonesRuns = new ArrayObject;
    }

    public function register(): void
    {
        $spec = $this->spec();
        $endpoint = (string) $spec->endpoint;
        Route::middleware(['web', 'auth'])->get((string) $spec->url, fn (Request $request): Response => $this->index($request));
        Route::middleware(['web', 'auth'])->post($endpoint.'/selection', fn (Request $request): Response => $this->select($request));
        Route::middleware(['web', 'auth'])->post($endpoint.'/reorder', fn (Request $request): Response => $this->reorder($request));
        Route::middleware(['web', 'auth'])->post($endpoint.'/actions/{key}', fn (Request $request, string $key): Response => $this->run($request, $key));
        Route::middleware(['web', 'auth'])->get($endpoint.'/actions/runs/{run}', fn (Request $request, string $run): Response => $this->poll($request, $run));
        Route::middleware(['web', 'auth'])->get($endpoint.'/export', fn (Request $request): Response => $this->export($request));
        if (isset($spec->views)) {
            Route::middleware(['web', 'auth'])->any($endpoint.'/views/{id?}', fn (Request $request, ?string $id = null): Response => $this->views($request, $id));
            Route::middleware(['web', 'auth'])->any(dirname($endpoint).'/{table}/views/{id?}', static fn (): Response => Answers::refusal(404))->where('table', '(?!'.preg_quote(basename($endpoint), '/').'$)[^/]+');
        }
        Route::middleware(['web', 'auth'])->get(dirname($endpoint).'/{table}/export', static fn (): Response => Export::refusal(404))->where('table', '(?!'.preg_quote(basename($endpoint), '/').'$)[^/]+');
        Route::middleware(['web', 'auth'])->post($endpoint.'/reveal', fn (Request $request): Response => $this->reveal($request));
        Route::middleware(['web', 'auth'])->post($endpoint.'/buttons/{key}', fn (Request $request, string $key): Response => $this->button($request, $key));
        $auth = $this->case->input->realtime->auth ?? null;
        if (is_string($auth)) {
            Route::middleware(['web', 'auth'])->post($auth, fn (Request $request): Response => $this->channel($request));
        }
    }

    private function spec(): stdClass
    {
        $table = $this->case->input->table ?? null;

        return $table instanceof stdClass ? $table : throw new LogicException('a table case without input.table');
    }

    private function actor(Request $request): CaseActor
    {
        return $this->app->actorOf($request) ?? abort(403);
    }

    private function can(CaseActor $actor, mixed $ability): bool
    {
        return is_string($ability) && in_array($ability, $actor->abilities, true);
    }

    /** The mask `$actor` receives `$column` under: a sensitive column without its `unmask`. */
    private function maskedFor(stdClass $column, CaseActor $actor, bool $declared = false): ?Mask
    {
        if (! isset($column->sensitive) || ! $declared && $this->control === 'unmasked') {
            return null;
        }

        return ! $declared && $this->can($actor, $column->sensitive->unmask ?? null) ? null : Mask::fromWire($column->sensitive->mask);
    }

    private function column(string $name): ?stdClass
    {
        $columns = [];
        foreach ($this->spec()->columns as $column) {
            $columns = [...$columns, $column, ...($column->columns ?? [])];
        }

        return array_find($columns, static fn (stdClass $column): bool => $column->name === $name);
    }

    /** The stored column a table column reads. */
    private static function source(stdClass $column): string
    {
        return (string) ($column->source ?? $column->name);
    }

    /**
     * The resource's rows in the actor's scope, by key, as plain values.
     *
     * @return list<array<string, int|string|null>>
     */
    private function rows(CaseActor $actor): array
    {
        return $this->read($this->app->scoped($this->case->input, $actor));
    }

    /**
     * Every row of the case table, whatever the scope (the `engine-trusted` control).
     *
     * @return list<array<string, int|string|null>>
     */
    private function allRows(): array
    {
        return $this->read(DB::connection(CaseApp::CONNECTION)->table((string) $this->case->input->resource->table));
    }

    /** @return list<array<string, int|string|null>> */
    private function read(Builder $query): array
    {
        $rows = [];
        foreach ($query->orderBy((string) $this->case->input->resource->key)->get() as $record) {
            $row = [];
            foreach ((array) $record as $name => $value) {
                $row[(string) $name] = is_int($value) || is_string($value) ? $value : null;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** One case column for `$actor`, `null` when it is left out (a media column without `media.see`). */
    private function built(stdClass $column, CaseActor $actor, bool $declared, bool $see): ?Column
    {
        $name = (string) $column->name;
        $built = match ($column->type) {
            'text' => Column::text($name, isset($column->format) ? TextFormat::from((string) $column->format) : null),
            'badge' => Column::badge($name),
            'actions' => Column::actions($name),
            'drag_handle' => Column::dragHandle($name),
            'relation' => match (true) {
                ($column->count ?? false) === true => Column::relationCount($name),
                ($column->many ?? false) === true => Column::relationMany($name, self::manyLimit($column)),
                default => Column::relation($name),
            },
            // D165 item 2: only with `media.see` too; the column's own `see` gates it below.
            'media' => $this->mediaSee($actor) ? Column::media($name) : null,
            'stack' => Column::stack($name, ...array_values(array_filter(array_map(
                fn (stdClass $child): ?Column => $this->built($child, $actor, $declared, $see),
                $column->columns,
            )))),
            default => throw new LogicException("the workbench builds no `{$column->type}` columns yet"),
        };
        if ($built === null) {
            return null;
        }
        if (is_string($column->title ?? null)) {
            $built->title($column->title);
        }
        if (isset($column->sensitive)) {
            // D245: an export file carries the mask for every actor.
            isset($column->sensitive->mask) ? $built->sensitiveMask(Mask::fromWire($column->sensitive->mask)) : $built->sensitive();
        }
        if ($see && is_string($column->see ?? null)) {
            $built->can($column->see);
        }
        $mask = $this->maskedFor($column, $actor, $declared);
        if ($mask !== null) {
            $built->masked($mask);
            if ($declared ? isset($column->sensitive->reveal) : $this->can($actor, $column->sensitive->reveal ?? null)) {
                $built->revealable();
            }
        } else {
            if (($column->sortable ?? false) === true) {
                $built->sortable();
            }
            if (($column->sortNulls ?? null) === 'first') {
                $built->sortNullsFirst();
            }
            if (($column->filterable ?? false) === true) {
                $built->filterable();
            }
            // On an engine table only the engine fields are searchable (D124 item 4).
            if (($column->searchable ?? false) === true && ($this->engineFields() === null || in_array($name, $this->engineFields(), true))) {
                $built->searchable();
            }
        }

        return $built;
    }

    /**
     * The case table for `$actor`, authorized: select filters list the values of the actor's own
     * rows, a column or filter with `see` is gated with `can()`, a masked column is never
     * sortable, filterable or searchable.
     *
     * @param  list<array<string, int|string|null>>  $rows
     */
    private function table(CaseActor $actor, array $rows, bool $declared = false): Table
    {
        $spec = $this->spec();
        $masked = [];
        foreach ($spec->columns as $column) {
            if ($this->maskedFor($column, $actor, $declared) !== null) {
                $masked[] = (string) $column->name;
            }
        }
        $open = static fn (array $names): array => array_values(array_filter(array_map(strval(...), $names), static fn (string $name): bool => ! in_array($name, $masked, true)));
        $see = $this->control !== 'no-see';
        $table = Table::make((string) $spec->id)->endpoint((string) $spec->endpoint)->title((string) $spec->title);
        foreach ($spec->columns as $column) {
            $built = $this->built($column, $actor, $declared, $see);
            if ($built !== null) {
                $table->column($built);
            }
        }
        foreach ($spec->filters ?? [] as $filter) {
            $over = (string) $filter->column;
            if (in_array($over, $masked, true)) {
                continue;
            }
            $column = $this->column($over);
            $built = match ($filter->type) {
                'select' => self::options(Filter::select((string) $filter->name), $column ?? throw new LogicException('a select over no column'), $rows),
                'text' => Filter::text((string) $filter->name),
                'date_range' => Filter::dateRange((string) $filter->name),
                default => throw new LogicException("the workbench builds no `{$filter->type}` filters yet"),
            };
            $title = $filter->title ?? $column->title ?? null;
            if (is_string($title)) {
                $built->title($title);
            }
            if (in_array($filter->strategy ?? null, ['exact', 'prefix'], true)) {
                $built->strategy(FilterStrategy::from($filter->strategy));
            }
            if (property_exists($filter, 'default')) {
                $built->default($filter->default);
            }
            if ($see && is_string($filter->see ?? null)) {
                $built->can($filter->see);
            }
            $table->filter($built);
        }
        $search = $spec->search ?? null;
        if ($search instanceof stdClass && ($search->enabled ?? false) === true) {
            $built = Search::fields(...$open($this->engineFields() ?? $search->fields ?? []));
            if ($this->engineFields() !== null) {
                $built->engine()->mode(SearchMode::Hybrid);
            }
            if (isset($search->allowlist)) {
                $built->allowlist(...$open($search->allowlist));
            }
            foreach ((array) ($search->normalize ?? []) as $field => $how) {
                if (! in_array((string) $field, $masked, true)) {
                    $built->normalize((string) $field, SearchNormalizer::from((string) $how));
                }
            }
            $table->search($built);
        }
        $table->sort((string) $spec->sort->default, ...$open($spec->sort->allowed));
        if (is_string($spec->reorder->column ?? null)) {
            $table->sortableRowsBy($spec->reorder->column);
        }
        if (isset($spec->perPageOptions)) {
            $table->pagination(Pagination::of((int) ($spec->perPage ?? TableQuery::DEFAULT_PER_PAGE), array_map(intval(...), $spec->perPageOptions)));
        } elseif (isset($spec->perPage)) {
            $table->perPage((int) $spec->perPage);
        }
        foreach ($spec->includes ?? [] as $include) {
            $offered = TableInclude::of((string) $include->name);
            if (is_string($include->see ?? null) && $see) {
                $offered->can($include->see);
            }
            $table->include($offered);
        }
        if (($spec->selectable ?? false) === true) {
            $table->selectable();
        }
        if (isset($spec->export)) {
            $export = TableExport::of(...array_map(static fn (string $format): ExportFormat => ExportFormat::from($format), $spec->export->formats));
            if (isset($spec->export->maxRows)) {
                $export->maxRows((int) $spec->export->maxRows);
            }
            if (isset($spec->export->delimiter)) {
                $export->delimiter(ExportDelimiter::from((string) $spec->export->delimiter));
            }
            if (isset($spec->export->filename)) {
                $export->filename((string) $spec->export->filename);
            }
            if (! is_string($spec->export->ability ?? null)) {
                throw new MalformedCase('the case export names no ability');
            }
            $this->control === 'export-open' ? $export->openToTableViewers() : $export->can($spec->export->ability);
            $table->export($export);
        }
        foreach ($spec->commands ?? [] as $command) {
            $built = match ([$command->scope, $command->kind]) {
                ['row', 'action'] => Command::rowAction((string) $command->key, (string) $command->title)->iconFromPayload(is_string($command->icon ?? null) ? $command->icon : null),
                ['bulk', 'action'] => Command::bulk((string) $command->key, (string) $command->title)->iconFromPayload(is_string($command->icon ?? null) ? $command->icon : null),
                default => throw new LogicException('the workbench builds row and bulk actions only'),
            };
            if (! $declared && is_string($command->ability ?? null)) {
                $built->can($command->ability);
            }
            $table->command($built);
        }

        if (isset($spec->views)) {
            $views = TableViews::make();
            if (isset($spec->views->max)) {
                $views->max((int) $spec->views->max);
            }
            $table->views($views->defaultState(Views::defaultState($this->viewStore(), $this->viewOwner($actor), (string) $spec->id)));
        }

        return $table->authorize($actor->abilities);
    }

    /**
     * The engine fields of an engine table (D124 item 4, D140): the declared search fields
     * that are columns without `see` or `sensitive`, whoever asks; null for an SQL search.
     *
     * @return list<string>|null
     */
    private function engineFields(): ?array
    {
        $search = $this->spec()->search ?? null;
        if (! $search instanceof stdClass || ($search->driver ?? null) !== 'engine') {
            return null;
        }

        return array_values(array_filter(array_map(strval(...), $search->fields ?? []), function (string $field): bool {
            $column = $this->column($field);

            return $column !== null && ! isset($column->see) && ! isset($column->sensitive);
        }));
    }

    /**
     * A select filter with the values of `$column` over the actor's rows, in their first order.
     *
     * @param  list<array<string, int|string|null>>  $rows
     */
    private static function options(Filter $filter, stdClass $column, array $rows): Filter
    {
        $seen = [];
        foreach ($rows as $row) {
            $value = $row[self::source($column)] ?? null;
            if (! is_string($value) || in_array($value, $seen, true)) {
                continue;
            }
            $seen[] = $value;
            $label = $column->labels->{$value} ?? $value;
            $filter->option($value, (string) $label);
        }

        return $filter;
    }

    private function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $all = $this->rows($actor);
        $table = $this->table($actor, $all);
        try {
            $query = $this->control === 'visit-reads-include'
                ? TableQuery::parseJson($table, Tables::raw($request))
                : Tables::query($request, $table);
        } catch (InvalidTableQuery $error) {
            if ($this->control !== 'drops-invalid') {
                throw $error;
            }
            $query = $error->filters->query;
        }
        // D124, D140: an engine only proposes keys, filtered by the actor's scope on the engine
        // side; `$all` is this request's read with the full scope, so a candidate outside it is
        // dropped, and the cells and `meta.total` come from it, never from the index.
        $ranked = null;
        $candidates = 0;
        $key = (string) $this->case->input->resource->key;
        if ($this->engineFields() !== null) {
            $term = EngineSearch::term($table, $query);
            if ($term !== null) {
                $engine = $this->app->engine();
                // The re-check: the scope (`$all`) and the applied filters.
                $reached = array_map(static fn (array $row): string => (string) $row[$key], array_filter($all, fn (array $row): bool => $this->matches($table, $query, $row, true)));
                $trusted = $this->control === 'engine-trusted';
                $candidates = count($engine->query($actor, $term, EngineSearch::MAX_CAP));
                $ranked = EngineSearch::rank(
                    static fn (int $limit): array => $engine->query($actor, $term, $limit),
                    static fn (array $keys): array => array_values(array_filter($keys, static fn (int|string $candidate): bool => $trusted || in_array((string) $candidate, $reached, true))),
                );
                if ($trusted) {
                    $all = $this->allRows();
                } elseif ($this->control === 'engine-cells') {
                    $all = array_map(static fn (array $row): array => [...$row, ...$engine->textOf((int) $row[$key])], $all);
                }
            }
        }
        $listed = array_values(array_filter($all, fn (array $row): bool => ($ranked === null || $ranked->has((int) $row[$key])) && $this->matches($table, $query, $row, $this->engineFields() !== null)));
        if ($ranked !== null && $query->rankOrder($table)) {
            $listed = $ranked->inRankOrder($listed, static fn (array $row): int => (int) $row[$key]);
        }
        if (! $query->rankOrder($table)) {
            $listed = $this->ordered($table, $query, $listed);
        }
        if ($this->control === 'sorts-masked') {
            $listed = $this->sortedPastQuery($request, $actor, $listed);
        }
        $total = $this->control === 'engine-counts-early' && $ranked !== null ? $candidates : count($listed);
        $buttons = $table->rowButtonKeys();
        $rows = [];
        foreach (array_slice($listed, $query->offset(), $query->perPage) as $record) {
            $row = $this->cells($table, $actor, $record, $request);
            if ($buttons !== []) {
                $row->buttons(...array_values(array_filter($buttons, fn (string $key): bool => $this->rowAllows($key, $record))));
            }
            if ($table->isSelectable()) {
                $row->selectable();
            }
            foreach ($this->spec()->commands ?? [] as $command) {
                $message = $command->rowConfirm->message ?? null;
                if (is_string($message)) {
                    $row = $table->rowConfirm($row, (string) $command->key, static fn (RowNames $names): ?string => self::confirmText($message, $names));
                }
            }
            $rows[] = $row;
        }
        $meta = $query->meta($total);
        $data = TableData::of($rows, $meta);
        // D120, D141: `$query->includes` holds only relations this actor is offered, read on a
        // plain-JSON call only.
        foreach ($query->includes as $name) {
            $data->include($name, $this->included($name, $actor, $listed, $rows));
        }
        if ($table->hasSelection()) {
            $data->selection($this->storedSelection($request, $table, $actor)->selection($total));
        }
        if (Client::of($request) !== Client::Json) {
            $page = Page::table($table, $table->visibleData($data));

            return $this->signedAnswer(Pages::render($this->control === 'no-query-errors' ? $page : $page->queryErrors($query))->toResponse($request));
        }

        return $this->signedAnswer(new JsonResponse($table->visibleData($data)));
    }

    /**
     * D247: `$listed` in the query's full order, NULLs last and the key last.
     *
     * @param  list<array<string, int|string|null>>  $listed
     * @return list<array<string, int|string|null>>
     */
    private function ordered(Table $table, TableQuery $query, array $listed): array
    {
        $order = array_map(fn (OrderKey $orderKey): array => [$orderKey, ($column = $this->column($orderKey->key)) === null ? $orderKey->key : self::source($column)], $query->order($table, (string) $this->case->input->resource->key));
        usort($listed, static function (array $a, array $b) use ($order): int {
            foreach ($order as [$orderKey, $source]) {
                $ordering = $orderKey->compare($a[$source] ?? null, $b[$source] ?? null, static fn (int|string $x, int|string $y): int => self::compare($x, $y));
                if ($ordering !== 0) {
                    return $ordering;
                }
            }

            return 0;
        });

        return $listed;
    }

    /**
     * `GET {endpoint}/export` (D245): the rows of the actor's table under the same scope, query
     * and (with `selection=1`) the stored selection, read again here, counted before any byte.
     */
    private function export(Request $request): Response
    {
        $actor = $this->actor($request);
        $all = $this->control === 'export-unscoped' ? $this->allRows() : $this->rows($actor);
        $table = $this->table($actor, $all);
        $export = Export::request($request, $table, 'case:'.$actor->nameInCase);
        $key = (string) $this->case->input->resource->key;
        $selected = $export->selection ? $this->storedSelection($request, $table, $actor) : null;
        $listed = array_values(array_filter($all, fn (array $row): bool => $this->matches($table, $export->query, $row)
            && ($selected === null || $selected->isSelected((int) $row[$key]))));
        if ($this->control !== 'export-unlimited') {
            $export->checkCount($table, count($listed));
        }
        $rows = array_map(fn (array $record): Row => $this->cells($table, $actor, $record, $request), $this->ordered($table, $export->query, $listed));
        $file = $export->file($table);
        $file->push(TableData::of($rows, $export->query->meta(count($listed))));

        return $export->answer($file);
    }

    /** D246: the view endpoints of the case table. */
    private function views(Request $request, ?string $id): Response
    {
        $actor = $this->actor($request);

        return Views::answer($request, $this->table($actor, []), $this->viewOwner($actor), $this->viewStore(), $id);
    }

    /** The owner of `$actor`'s views: the user and its team (the `views-shared` control: the team alone). */
    private function viewOwner(CaseActor $actor): ViewOwner
    {
        // One tenant per actor (D246 "not yet checked"): the team the case lists, kept across `becomes`.
        $listed = array_find($this->case->actors ?? [], static fn (CaseActor $one): bool => (string) $one->id === (string) $actor->id) ?? $actor;
        $team = $listed->attributes['team_id'] ?? null;
        $team = is_scalar($team) ? (string) $team : null;

        return $this->control === 'views-shared' ? new ViewOwner('team', (string) $team) : new ViewOwner('user', (string) $actor->id, $team);
    }

    private function viewStore(): DatabaseViewStore
    {
        if (! DB::connection(CaseApp::CONNECTION)->getSchemaBuilder()->hasTable(DatabaseViewStore::TABLE)) {
            $migration = require __DIR__.'/../../database/migrations/0000_00_00_000002_create_xitekit_table_views_table.php';
            $migration->up();
        }

        return new DatabaseViewStore(CaseApp::CONNECTION);
    }

    /**
     * The entries of include `$name` for the page's rows: a to-many relation's records of each
     * row, a to-one relation's record the row points at (`null` outside the scope exactly as
     * when there is none, D194).
     *
     * @param  list<array<string, int|string|null>>  $listed
     * @param  list<Row>  $rows
     * @return list<array{Key, Included}>
     */
    private function included(string $name, CaseActor $actor, array $listed, array $rows): array
    {
        $relation = $this->case->input->resource->relations->{$name};
        $key = (string) $this->case->input->resource->key;
        $entries = [];
        foreach ($rows as $row) {
            $parent = $row->key->value;
            if ($relation->kind === 'belongs_to') {
                $record = array_find($listed, static fn (array $record): bool => $record[$key] === $parent);
                $target = $record[(string) $relation->foreignKey] ?? null;
                $one = is_int($target) ? ($this->relatedRows($name, $actor, $target, $this->control === 'to-one-unscoped')[0] ?? null) : null;
                $entries[] = [$row->key, Included::one($one)];

                continue;
            }
            $entries[] = [$row->key, Included::many($this->relatedRows($name, $actor, (int) $parent))];
        }

        return $entries;
    }

    /**
     * The related records of relation `$name` (D120 items 3 and 4): for a `has_many` relation
     * those of the row `$parent`, for a `belongs_to` relation the one whose key is `$parent`;
     * only those inside the relation's own scope, by key, their cells as the include's columns
     * are authorized for the actor (hidden ones dropped, sensitive ones masked).
     *
     * @return list<RelatedRow>
     */
    private function relatedRows(string $name, CaseActor $actor, int $parent, bool $unscoped = false): array
    {
        $relation = $this->case->input->resource->relations->{$name};
        $column = match ($relation->kind) {
            'has_many' => (string) $relation->foreignKey,
            'belongs_to' => ($relation->ownerKey ?? 'id') === 'id' ? 'id' : throw new LogicException('the workbench reads belongs_to includes on the related id'),
            default => throw new LogicException("the workbench includes no `{$relation->kind}` relations"),
        };
        $include = array_find($this->spec()->includes, static fn (stdClass $include): bool => $include->name === $name)
            ?? throw new LogicException("an applied include `{$name}` is not declared");
        $related = Table::make($name);
        foreach ($include->columns as $spec) {
            $built = Column::text((string) $spec->name, isset($spec->format) ? TextFormat::from((string) $spec->format) : null);
            if (is_string($spec->see ?? null) && $this->control !== 'no-see') {
                $built->can($spec->see);
            }
            $mask = $this->maskedFor($spec, $actor);
            if ($mask !== null) {
                $built->masked($mask);
            }
            $related->column($built);
        }
        $related->authorize($actor->abilities);
        $query = $unscoped
            ? DB::connection(CaseApp::CONNECTION)->table((string) $relation->table)
            : $this->app->scopedTable((string) $relation->table, self::relationScope($relation), $actor);
        $records = $query->where($column, $parent)->orderBy('id')->get();
        if ($this->control === 'include-cap-before-scope') {
            $first = DB::connection(CaseApp::CONNECTION)->table((string) $relation->table)->where($column, $parent)->orderBy('id')->limit(TableInclude::MAX_INCLUDED)->pluck('id')->all();
            $records = $records->filter(static fn (stdClass $record): bool => in_array($record->id, $first, true));
        }
        $out = [];
        foreach ($records as $record) {
            $cells = [];
            foreach ($include->columns as $spec) {
                $stored = $record->{(string) $spec->name} ?? null;
                $mask = $this->maskedFor($spec, $actor);
                $cells[(string) $spec->name] = match (true) {
                    $mask !== null => ($masked = $mask->apply($stored)) === null ? Cell::null() : Cell::masked($masked),
                    $stored === null => Cell::null(),
                    ($spec->format ?? null) === 'phone' => self::phoneCell((string) $stored),
                    default => Cell::of(is_int($stored) ? $stored : (string) $stored),
                };
            }
            $out[] = RelatedRow::forTable($related, (int) $record->id, $cells);
        }

        return $out;
    }

    /**
     * Whether `$row` meets the applied filters and search. The search reads the fields of the
     * actor's own table (a masked or hidden column is not among them), never the declaration.
     *
     * @param  array<string, int|string|null>  $row
     */
    private function matches(Table $table, TableQuery $query, array $row, bool $engine = false): bool
    {
        foreach ($query->filters as $name => $input) {
            $filter = array_find($this->spec()->filters ?? [], static fn (stdClass $filter): bool => $filter->name === $name)
                ?? throw new LogicException("an applied filter `{$name}` is not declared");
            $column = $this->column((string) $filter->column);
            $stored = $row[$column === null ? (string) $filter->column : self::source($column)] ?? null;
            $stored = $stored === null ? null : (string) $stored;
            $hit = match ($input->kind) {
                FilterInputKind::Text => ($filter->strategy ?? null) === 'prefix'
                    ? $stored !== null && str_starts_with(mb_strtolower($stored), mb_strtolower((string) $input->value))
                    : $stored === $input->value,
                FilterInputKind::Choice => $stored === (is_string($input->value) ? $input->value : null),
                FilterInputKind::DateRange => $stored !== null && self::inDays(substr($stored, 0, 10), $input),
                default => throw new LogicException("the workbench applies no {$input->kind->name} filter"),
            };
            if (! $hit) {
                return false;
            }
        }
        $searched = $this->control === 'searches-masked'
            ? array_map(strval(...), $this->spec()->search->fields ?? [])
            : $table->searchKeys();
        $normalize = (array) ($this->spec()->search->normalize ?? []);
        $digits = static fn (string $field): bool => ($normalize[$field] ?? null) === 'digits';
        // An engine table never searches its term in SQL, a term below `minLength` included.
        $term = $engine ? '' : trim($query->search->term);
        if ($term !== '' && ! array_any($searched, fn (string $field): bool => $this->contains($row, $field, $term, $digits($field)))) {
            return false;
        }
        foreach ($query->search->fields as $field => $fieldTerm) {
            if (! $this->contains($row, (string) $field, (string) $fieldTerm, $digits((string) $field))) {
                return false;
            }
        }

        return true;
    }

    private static function inDays(string $day, FilterInput $input): bool
    {
        $range = is_array($input->value) ? $input->value : [];
        $from = $range['from'] ?? null;
        $to = $range['to'] ?? null;

        return (! is_string($from) || $day >= $from) && (! is_string($to) || $day <= $to);
    }

    /** @param array<string, int|string|null> $row */
    private function contains(array $row, string $field, string $term, bool $digitsOnly): bool
    {
        $column = $this->column($field);
        $value = $column === null ? null : ($row[self::source($column)] ?? null);
        if ($value === null) {
            return false;
        }
        $value = (string) $value;
        if ($digitsOnly) {
            $term = preg_replace('/\D/', '', $term) ?? '';

            return $term !== '' && str_contains(preg_replace('/\D/', '', $value) ?? '', $term);
        }

        return str_contains(mb_strtolower($value), mb_strtolower($term));
    }

    private static function compare(int|string|null $a, int|string|null $b): int
    {
        if ($a === null || $b === null) {
            return ($a === null ? 0 : 1) - ($b === null ? 0 : 1);
        }
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a <=> (float) $b;
        }

        return strcmp((string) $a, (string) $b);
    }

    /**
     * The `sorts-masked` control: a `sort` on a masked column applied from the raw query.
     *
     * @param  list<array<string, int|string|null>>  $listed
     * @return list<array<string, int|string|null>>
     */
    private function sortedPastQuery(Request $request, CaseActor $actor, array $listed): array
    {
        parse_str((string) $request->server->get('QUERY_STRING', ''), $raw);
        $sort = $raw['sort'] ?? null;
        if (! is_string($sort)) {
            return $listed;
        }
        $name = ltrim($sort, '-');
        $column = $this->column($name);
        if ($column !== null && $this->maskedFor($column, $actor) !== null) {
            usort($listed, static fn (array $a, array $b): int => (str_starts_with($sort, '-') ? -1 : 1) * self::compare($a[$name] ?? null, $b[$name] ?? null));
        }

        return $listed;
    }

    /** @param array<string, int|string|null> $record */
    private function cells(Table $table, CaseActor $actor, array $record, Request $request): Row
    {
        $key = $record[(string) $this->case->input->resource->key] ?? null;
        $row = Row::of(is_int($key) ? $key : throw new LogicException('the workbench lists integer keys only'));
        $sent = [];
        foreach ($table->columns() as $column) {
            foreach ([$column, ...$column->children()] as $part) {
                if ($column->isSent() && ($part->isSent() || $this->control === 'stack-cells-unfiltered')) {
                    $sent[] = $part->name;
                }
            }
        }
        $columns = [];
        foreach ($this->spec()->columns as $column) {
            $columns = [...$columns, ...($column->type === 'stack' ? $column->columns : [$column])];
        }
        foreach ($columns as $column) {
            $name = (string) $column->name;
            if (! in_array($name, $sent, true) || in_array($column->type, ['actions', 'drag_handle'], true)) {
                continue;
            }
            if ($column->type === 'media') {
                $cell = $this->mediaCell($key, $request);
                if ($cell !== null) {
                    $row->cell($name, $cell);
                }

                continue;
            }
            if ($column->type === 'relation') {
                $cell = $this->relationCell($column, $actor, $key, $record);
                if ($cell !== null) {
                    $row->cell($name, $cell);
                }

                continue;
            }
            $stored = $record[self::source($column)] ?? null;
            $mask = $this->maskedFor($column, $actor);
            $row->cell($name, match (true) {
                $mask !== null => ($masked = $mask->apply($stored)) === null ? Cell::null() : Cell::masked($masked),
                $stored === null => Cell::null(),
                default => $this->cell($column, $stored, $record),
            });
        }

        return $row;
    }

    /** D210: an answer of a signed media cells case is exactly `no-store` (control `rows-stored`: stored privately). */
    private function signedAnswer(Response $answer): Response
    {
        if (! isset($this->case->input->media->signed)) {
            return $answer;
        }

        return $this->control === 'rows-stored' ? ExactHeaderBag::cacheControl($answer, 'private, max-age=600') : SignedMedia::answer($answer);
    }

    /** D165 item 2: whether the actor holds the case's `media.see` (control `blocks-unfiltered`: always). */
    private function mediaSee(CaseActor $actor): bool
    {
        return $this->control === 'blocks-unfiltered' || $this->can($actor, $this->case->input->media->see ?? null);
    }

    /**
     * D165 item 2: the row's own media in id order at the checked endpoint; none is no cell. In a
     * signed case each URL is signed for this actor and login session (D210; control
     * `cells-unsigned` sends the endpoint URL with a dead `?expires=0`).
     */
    private function mediaCell(int $key, Request $request): ?Cell
    {
        $media = $this->case->input->media;
        $signer = isset($media->signed) && $this->control !== 'cells-unsigned' ? CaseMedia::signer($media) : null;
        $unsigned = isset($media->signed) && $this->control === 'cells-unsigned';
        $items = [];
        foreach (DB::connection(CaseApp::CONNECTION)->table((string) $media->table)->where((string) $media->foreignKey, $key)->orderBy('id')->get() as $file) {
            $path = str_replace('{id}', (string) $file->id, (string) $media->url);
            $items[] = Media::of((int) $file->id, $signer?->url($request, $path) ?? ($unsigned ? $path.'?expires=0' : $path), null, (string) $file->name, (string) $file->mime);
        }

        return $items === [] ? null : Cell::empty()->media($items);
    }

    /**
     * A relation cell of record `$key` (D90, D145): a counter or many relation over the related
     * rows inside the related resource's own scope, linked to the related table for actors with
     * the link's `see`; a single relation as `{id, v, href?}`, absent when the related record is
     * outside the scope or there is none, alike.
     *
     * @param  array<string, int|string|null>  $record
     */
    private function relationCell(stdClass $column, CaseActor $actor, int $key, array $record): ?Cell
    {
        $relation = $this->case->input->resource->relations->{(string) $column->relation};
        $many = ($column->count ?? false) === true || ($column->many ?? false) === true;
        if ($relation->kind !== ($many ? 'has_many' : 'belongs_to')) {
            throw new LogicException('a counter or many relation reads a has_many relation, a single one a belongs_to');
        }
        if (($column->count ?? false) === true) {
            return Cell::count($this->relationQuery($relation, $actor, $key)->count(), $this->relatedLink($column, $actor, $key));
        }
        if (($column->many ?? false) === true) {
            $listed = $this->relationQuery($relation, $actor, $key)->limit(self::manyLimit($column))->get();
            $total = $this->control === 'relation-more-unscoped'
                ? DB::connection(CaseApp::CONNECTION)->table((string) $relation->table)->where((string) $relation->foreignKey, $key)->count()
                : $this->relationQuery($relation, $actor, $key)->count();
            $items = [];
            foreach ($listed as $related) {
                $id = (int) $related->id;
                $items[] = CellItem::of((string) ($related->{(string) $relation->label} ?? ''), $id, $this->itemPage($column, $actor, $id));
            }

            return Cell::items($items, $total - count($items), $this->relatedLink($column, $actor, $key));
        }
        $foreign = $record[(string) $relation->foreignKey] ?? null;
        if (! is_int($foreign)) {
            return null;
        }
        $related = $this->relationQuery($relation, $actor, $foreign)->first();
        if ($related === null) {
            return $this->control === 'relation-neutral-cell' ? Cell::of('Not available') : null;
        }
        $id = (int) $related->{(string) $relation->ownerKey};

        return Cell::relation((string) ($related->{(string) $relation->label} ?? ''), $this->itemPage($column, $actor, $id))->id($id);
    }

    /** The related rows of record `$key` inside the related resource's scope, by key. */
    private function relationQuery(stdClass $relation, CaseActor $actor, int $key): Builder
    {
        $column = match ($relation->kind) {
            'has_many' => (string) $relation->foreignKey,
            'belongs_to' => (string) $relation->ownerKey,
            default => throw new LogicException("the workbench reads no `{$relation->kind}` relations"),
        };

        return $this->app->scopedTable((string) $relation->table, self::relationScope($relation), $actor)
            ->where($column, $key)->orderBy($relation->kind === 'has_many' ? 'id' : $column);
    }

    /** A relation's own scope; the workbench reads no relation without one (fail closed). */
    private static function relationScope(stdClass $relation): stdClass
    {
        return $relation->scope instanceof stdClass ? $relation->scope : throw new LogicException('a relation without its own scope');
    }

    private static function manyLimit(stdClass $column): int
    {
        return is_int($column->limit ?? null) ? $column->limit : 5;
    }

    /** The related record's page for actors with the column's `item.see` (D90 item 3). */
    private function itemPage(stdClass $column, CaseActor $actor, int $id): ?string
    {
        $item = $column->item ?? null;
        if (! $item instanceof stdClass || ! is_string($item->page ?? null)) {
            return null;
        }

        return $this->control === 'no-see' || ! isset($item->see) || $this->can($actor, $item->see) ? str_replace('{key}', (string) $id, $item->page) : null;
    }

    /**
     * The related-table link of a counter or many relation (D90 item 4, D145), for actors with
     * the link's `see`, on every row. The case declares no table for the related page, so this
     * stands in for it: an application passes its real related table, authorized for the actor.
     */
    private function relatedLink(stdClass $column, CaseActor $actor, int $key): ?string
    {
        $link = $column->link ?? null;
        if (! $link instanceof stdClass || $this->control !== 'no-see' && isset($link->see) && ! $this->can($actor, $link->see)) {
            return null;
        }
        $filter = (string) $link->filter;
        $related = Table::make('related')->filter(($link->list ?? false) === true && $this->control !== 'relation-link-scalar'
            ? Filter::asyncSelect($filter, $filter)->multiple()
            : Filter::number($filter));
        foreach ($this->control === 'relation-link-no-blank' ? [] : $link->blank ?? [] as $blank) {
            $related->filter(Filter::select((string) $blank)->option('any', 'Any')->default('any'));
        }

        return $related->authorize($actor->abilities)->relatedHref((string) $link->page, $filter, $key);
    }

    /** @param array<string, int|string|null> $record */
    private function cell(stdClass $column, int|string $stored, array $record): Cell
    {
        $text = (string) $stored;

        return match (true) {
            ($column->format ?? null) === 'money' => Cell::money(Money::parse($text, (string) $record[(string) $column->currency]), self::moneyText($text, (string) $record[(string) $column->currency])),
            ($column->format ?? null) === 'phone' => self::phoneCell($text),
            ($column->format ?? null) === 'enum' && isset($column->labels) => Cell::of($stored)->text((string) $column->labels->{$text}),
            $column->type === 'badge' => self::badge($column, $text),
            default => Cell::of($stored),
        };
    }

    private static function badge(stdClass $column, string $value): Cell
    {
        $cell = Cell::of($value);
        if (is_string($column->labels->{$value} ?? null)) {
            $cell->text($column->labels->{$value});
        }
        if (is_string($column->colors->{$value} ?? null)) {
            $cell->color($column->colors->{$value});
        }

        return $cell;
    }

    /** `$amount` in `$currency` as the spec's dataset shows it (`$12.50`, `¥1,200`, `€40.00`). */
    public static function moneyText(string $amount, string $currency): string
    {
        $symbol = match ($currency) {
            'USD' => '$',
            'EUR' => '€',
            'JPY' => '¥',
            default => throw new LogicException("the workbench formats no {$currency}"),
        };
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return $symbol.number_format((int) $whole).($fraction === '' ? '' : '.'.$fraction);
    }

    /** A phone cell for the NANP and Ukrainian mobile numbers of the spec's dataset. */
    public static function phoneCell(string $number): Cell
    {
        [$phone, $formatted] = self::phone($number);

        return Cell::of($phone)->format(TextFormat::Phone)->formatted($formatted);
    }

    /** @return array{Phone, string} the phone and its international text */
    private static function phone(string $number): array
    {
        if (preg_match('/^\+1(\d{3})(\d{3})(\d{4})$/D', $number, $nanp) === 1) {
            [$country, $formatted] = ['US', "+1 {$nanp[1]} {$nanp[2]} {$nanp[3]}"];
        } elseif (preg_match('/^\+380(\d{2})(\d{3})(\d{4})$/D', $number, $ua) === 1) {
            [$country, $formatted] = ['UA', "+380 {$ua[1]} {$ua[2]} {$ua[3]}"];
        } else {
            throw new LogicException("the workbench formats no {$number}");
        }

        return [new Phone($number, $country), $formatted];
    }

    /** Whether the row policy of command `$key` (its `rows` conditions) allows it on `$row`. */
    private function rowAllows(string $key, array $row): bool
    {
        foreach ($this->spec()->commands ?? [] as $command) {
            if ($command->key !== $key) {
                continue;
            }
            foreach ($command->rows ?? [] as $condition) {
                if (! in_array($row[(string) $condition->column] ?? null, $condition->in, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** `$message` with each `{column}` replaced by the row's sent unmasked text; null when one is not available (D96). */
    private static function confirmText(string $message, RowNames $names): ?string
    {
        $missing = false;
        $text = preg_replace_callback('/\{([^}]*)\}/', static function (array $match) use ($names, &$missing): string {
            $value = $names->text($match[1]);
            if ($value === null) {
                $missing = true;
            }

            return (string) $value;
        }, $message);

        return $missing || $text === null ? null : $text;
    }

    /** The session key of the selection of `$table` by `$actor`: by table id and actor. */
    private static function selectionKey(Table $table, CaseActor $actor): string
    {
        return '_case_selection.'.$table->id.'.'.$actor->nameInCase;
    }

    private function storedSelection(Request $request, Table $table, CaseActor $actor): SelectedRows
    {
        $stored = $request->session()->get(self::selectionKey($table, $actor));

        return SelectedRows::fromArray(is_array($stored) ? $stored : []);
    }

    /**
     * The case resource's rows in the actor's scope, as the call endpoints reach them; `$narrow`
     * limits them further (a detail widget's rows of one record).
     *
     * @param  (Closure(Builder): Builder)|null  $narrow
     */
    public function scope(CaseActor $actor, ?Closure $narrow = null): Scope
    {
        return BuilderScope::over(fn () => $this->scopedRows($actor, $narrow), (string) $this->case->input->resource->key);
    }

    /** @param  (Closure(Builder): Builder)|null  $narrow */
    private function scopedRows(CaseActor $actor, ?Closure $narrow): Builder
    {
        $rows = $this->app->scoped($this->case->input, $actor);

        return $narrow === null ? $rows : $narrow($rows);
    }

    /** `POST {endpoint}/selection`: kept in the actor's session for this table. */
    private function select(Request $request): Response
    {
        $actor = $this->actor($request);
        $all = $this->rows($actor);
        $table = $this->table($actor, $all);
        $select = Calls::selection($request, $table, $this->scope($actor));
        $stored = $this->storedSelection($request, $table, $actor)->apply($select);
        $request->session()->put(self::selectionKey($table, $actor), $stored->toArray());

        $answer = new JsonResponse($stored->selection(count($all)));
        if ($this->control === 'grants-cors') {
            $answer->headers->set('Access-Control-Allow-Origin', (string) $request->headers->get('Origin', '*'));
        }

        return $answer;
    }

    /** `POST {endpoint}/reorder`: every row through the scope, then the reorder ability. */
    private function reorder(Request $request): Response
    {
        $actor = $this->actor($request);
        $table = $this->table($actor, $this->rows($actor));
        [$reorder] = Calls::reorder($request, $table, $this->scope($actor));
        $ability = $this->spec()->reorder->ability ?? null;
        if ($this->control !== 'reorders-without-right' && is_string($ability) && ! $this->can($actor, $ability)) {
            abort(403);
        }
        $this->moveRows($actor, $reorder);

        return response()->noContent();
    }

    /**
     * `POST {endpoint}/actions/{key}`: against the declared table (`404` for an unknown action,
     * `403` without its ability), a foreground run over the stored selection only, each row
     * reached again through the scope and checked against the action's row policy; refused rows
     * count as failed. The run is kept for this table, actor and login session.
     */
    private function run(Request $request, string $key): Response
    {
        $actor = $this->actor($request);
        [$action, $run] = Calls::run($request, $this->table($actor, [], true), $key);
        $spec = array_find($this->spec()->commands ?? [], static fn (stdClass $command): bool => $command->key === $action->key)
            ?? throw new LogicException('an offered action the case does not declare');
        if ($this->control !== 'runs-without-right' && is_string($spec->ability ?? null) && ! $this->can($actor, $spec->ability)) {
            abort(403);
        }
        // The case actions take no parameters, and this workbench issues no locked state: any
        // field is unknown and any sent state cannot resolve (D66), both a `422`.
        if ((array) $run->fields !== []) {
            return new JsonResponse(['message' => 'The given data was invalid.', 'errors' => array_fill_keys(array_map(strval(...), array_keys((array) $run->fields)), ['This field is not accepted.'])], 422);
        }
        if ($run->state !== null) {
            return new JsonResponse(['message' => 'The given data was invalid.', 'errors' => [$action->key => ['The selection is no longer available.']]], 422);
        }
        $table = $this->table($actor, []);
        $selection = $this->storedSelection($request, $table, $actor);
        $keyColumn = (string) $this->case->input->resource->key;
        $candidates = array_map(static fn (array $row): Key => Key::of((int) $row[$keyColumn]), $this->rows($actor));
        $rows = $this->control === 'runs-sent-keys'
            ? Records::reachPresent($this->scope($actor), array_map(static fn (mixed $key): Key => Key::of($key), $request->json('keys', [])))
            : Records::reachSelected($this->scope($actor), $selection, $candidates);
        $failed = 0;
        foreach ($rows as $reached) {
            $record = array_map(static fn (mixed $value): int|string|null => is_int($value) || is_string($value) ? $value : null, (array) $reached->record);
            if (! $this->rowAllows($action->key, $record)) {
                $failed++;

                continue;
            }
            $this->app->scoped($this->case->input, $actor)->where($keyColumn, $reached->key->value)->update((array) $spec->effect->set);
        }
        // A foreground run, also when `background` was asked for: it is over before the answer.
        $progress = RunProgress::of(count($rows) - $failed, count($rows), $failed, true);
        $id = Runs::start($request, $table->id, $progress);
        $this->everyonesRuns[$id->value] = $progress;

        return new JsonResponse($run->inBackground() ? RunStarted::background($id) : RunStarted::finished($id, $progress));
    }

    /** `GET {endpoint}/actions/runs/{runId}`: only a run of this table this actor started in this login session. */
    private function poll(Request $request, string $run): Response
    {
        $actor = $this->actor($request);
        $id = Calls::runId($request, $this->table($actor, [], true), $run);
        $progress = $this->control === 'runs-unbound'
            ? ($this->everyonesRuns[$id->value] ?? null)
            : Runs::progress($request, (string) $this->spec()->id, $id);
        if ($progress === null) {
            abort(404);
        }

        $answer = ExactHeaderBag::cacheControl(new JsonResponse($progress), 'no-store');
        if ($this->control === 'polls-name-run') {
            $answer->headers->set('X-Case-Run', $id->value);
        }

        return $answer;
    }

    /**
     * `POST {realtime.auth}`: the Pusher-style channel authorization of a run channel (D82),
     * only for the actor and login session that started the run; a bare `403` for every other
     * name. Both answers are `no-store`.
     */
    private function channel(Request $request): Response
    {
        $name = $request->json('channel_name');
        $socket = $request->json('socket_id');
        $allowed = is_string($name) && is_string($socket) && ($this->control === 'channels-unbound'
            ? RunId::fromChannel($name) !== null
            : Runs::ownsChannel($request, $name));
        if (! $allowed) {
            return ExactHeaderBag::cacheControl(new JsonResponse(['message' => 'This action is unauthorized.'], 403), 'no-store');
        }
        // A synthetic signature: the case checks who is authorized, not the broadcaster's math.
        $signature = hash_hmac('sha256', $socket.':'.$name, 'case-broadcast-key');

        return ExactHeaderBag::cacheControl(new JsonResponse(['auth' => 'case-key:'.$signature]), 'no-store');
    }

    /**
     * `POST {endpoint}/buttons/{key}`: against the declared table, the row through the scope
     * (`404`), then the command's ability and its row policy on the reached row (`403`), then
     * the effect through the scoped query (`204`).
     */
    private function button(Request $request, string $key): Response
    {
        $actor = $this->actor($request);
        $scope = $this->control === 'buttons-unscoped'
            ? BuilderScope::over(fn () => DB::connection(CaseApp::CONNECTION)->table((string) $this->case->input->resource->table), (string) $this->case->input->resource->key)
            : $this->scope($actor);
        $button = Calls::button($request, $this->table($actor, [], true), $key, (string) $this->spec()->url, $scope);
        $spec = array_find($this->spec()->commands ?? [], static fn (stdClass $command): bool => $command->key === $button->command->key)
            ?? throw new LogicException('an offered command the case does not declare');
        if (is_string($spec->ability ?? null) && ! $this->can($actor, $spec->ability)) {
            $button->forbidden();
        }
        $row = $button->row ?? throw new LogicException('the workbench declares row commands only');
        $record = array_map(static fn (mixed $value): int|string|null => is_int($value) || is_string($value) ? $value : null, (array) $row->record);
        if ($this->control !== 'buttons-row-unchecked' && ! $this->rowAllows($button->command->key, $record)) {
            $button->forbidden();
        }
        $keyColumn = (string) $this->case->input->resource->key;
        $query = $this->control === 'buttons-unscoped'
            ? DB::connection(CaseApp::CONNECTION)->table((string) $this->case->input->resource->table)
            : $this->app->scoped($this->case->input, $actor);
        $query->where($keyColumn, $row->key->value)->update((array) $spec->effect->set);

        return $button->answer();
    }

    /**
     * Reassigns the order values of the rows a valid reorder call names, every statement inside
     * the actor's scope and in one transaction: `order` gives the named rows their own positions
     * in the named order; `up` and `down` swap with the neighbour in the scope (none at an edge).
     * `$narrow` limits the rows further, as in {@see self::scope()}.
     *
     * @param  (Closure(Builder): Builder)|null  $narrow
     */
    public function moveRows(CaseActor $actor, ReorderRequest $reorder, ?Closure $narrow = null): void
    {
        $order = (string) $this->spec()->reorder->column;
        $key = (string) $this->case->input->resource->key;
        DB::connection(CaseApp::CONNECTION)->transaction(function () use ($actor, $reorder, $order, $key, $narrow): void {
            $scoped = fn () => $this->control === 'reorders-unscoped'
                ? DB::connection(CaseApp::CONNECTION)->table((string) $this->case->input->resource->table)
                : $this->scopedRows($actor, $narrow);
            /** @var list<array{int, int}> $rows */
            $rows = [];
            foreach ($scoped()->orderBy($order)->orderBy($key)->get() as $row) {
                $rows[] = [(int) $row->{$key}, (int) $row->{$order}];
            }
            $ids = array_map(static fn (Key $named): int => is_int($named->value) ? $named->value : (int) (Key::fromUrl($named->value)?->value ?? abort(404)), $reorder->keys);
            $moves = [];
            if ($reorder->op === 'order') {
                $positions = array_column(array_values(array_filter($rows, static fn (array $row): bool => in_array($row[0], $ids, true))), 1);
                if (count($positions) !== count($ids)) {
                    abort(404);
                }
                sort($positions);
                $moves = array_map(null, $ids, $positions);
            } else {
                $at = array_find_key($rows, static fn (array $row): bool => $row[0] === $ids[0]) ?? abort(404);
                $neighbour = $reorder->op === 'up' ? $at - 1 : $at + 1;
                if (isset($rows[$neighbour])) {
                    $moves = [[$rows[$at][0], $rows[$neighbour][1]], [$rows[$neighbour][0], $rows[$at][1]]];
                }
            }
            foreach ($moves as [$id, $position]) {
                $scoped()->where($key, $id)->update([$order => $position]);
            }
        });
    }

    /**
     * `POST {endpoint}/reveal` (§6a.5): against the table as declared (every sensitive column
     * masked, `revealable` where it declares `reveal`), so an actor without the right gets the
     * `403`, not a `404`; then the right, the audit entry and the raw value.
     */
    private function reveal(Request $request): Response
    {
        $actor = $this->actor($request);
        $reveal = Calls::reveal($request, $this->table($actor, [], true), $this->scope($actor));
        $column = $this->column($reveal->request->column) ?? throw new LogicException('a revealable column the case does not declare');
        if ($this->control !== 'reveals-without-right' && ! $this->can($actor, $column->sensitive->reveal ?? null)) {
            abort(403);
        }
        $record = $reveal->row->record;
        assert($record instanceof stdClass);
        $stored = $record->{self::source($column)} ?? null;
        $value = match (true) {
            $stored === null => null,
            ($column->format ?? null) === 'phone' => self::phone((string) $stored)[0],
            default => (string) $stored,
        };
        $audit = $this->control === 'reveals-unaudited'
            ? static fn (array $entry): null => null
            : $this->app->audit(...);

        return $reveal->answer($actor->id, (string) $this->case->input->resource->name, $value, static fn (AuditEntry $entry) => $audit($entry->toArray()));
    }
}
