<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use LogicException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\Access\Scope;
use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\Money\Money;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Core\Phone;
use Xite\Xitekit\Core\Table\Cell;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Command;
use Xite\Xitekit\Core\Table\Filter;
use Xite\Xitekit\Core\Table\FilterInput;
use Xite\Xitekit\Core\Table\FilterInputKind;
use Xite\Xitekit\Core\Table\FilterStrategy;
use Xite\Xitekit\Core\Table\Pagination;
use Xite\Xitekit\Core\Table\Row;
use Xite\Xitekit\Core\Table\RowNames;
use Xite\Xitekit\Core\Table\Search;
use Xite\Xitekit\Core\Table\SearchNormalizer;
use Xite\Xitekit\Core\Table\SelectedRows;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableData;
use Xite\Xitekit\Core\Table\TableQuery;
use Xite\Xitekit\Core\Table\TextFormat;
use Xite\Xitekit\Laravel\BuilderScope;
use Xite\Xitekit\Laravel\Calls;
use Xite\Xitekit\Laravel\Client;
use Xite\Xitekit\Laravel\InvalidTableQuery;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\Tables;
use Xite\Xitekit\Testing\Cases\CaseActor;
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
 */
final readonly class CaseTables
{
    public function __construct(private CaseApp $app, private ResourceCase $case, private ?string $control) {}

    public function register(): void
    {
        $spec = $this->spec();
        $endpoint = (string) $spec->endpoint;
        Route::middleware(['web', 'auth'])->get((string) $spec->url, fn (Request $request): Response => $this->index($request));
        Route::middleware(['web', 'auth'])->post($endpoint.'/selection', fn (Request $request): Response => $this->select($request));
        Route::middleware(['web', 'auth'])->post($endpoint.'/reorder', fn (Request $request): Response => $this->reorder($request));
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
    private function maskedFor(stdClass $column, CaseActor $actor): ?Mask
    {
        if ($this->control === 'unmasked' || ! isset($column->sensitive)) {
            return null;
        }

        return $this->can($actor, $column->sensitive->unmask ?? null) ? null : Mask::fromWire($column->sensitive->mask);
    }

    private function column(string $name): ?stdClass
    {
        return array_find($this->spec()->columns, static fn (stdClass $column): bool => $column->name === $name);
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
        $rows = [];
        foreach ($this->app->scoped($this->case->input, $actor)->orderBy((string) $this->case->input->resource->key)->get() as $record) {
            $row = [];
            foreach ((array) $record as $name => $value) {
                $row[(string) $name] = is_int($value) || is_string($value) ? $value : null;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * The case table for `$actor`, authorized: select filters list the values of the actor's own
     * rows, a column or filter with `see` is gated with `can()`, a masked column is never
     * sortable, filterable or searchable.
     *
     * @param  list<array<string, int|string|null>>  $rows
     */
    private function table(CaseActor $actor, array $rows): Table
    {
        $spec = $this->spec();
        $masked = [];
        foreach ($spec->columns as $column) {
            if ($this->maskedFor($column, $actor) !== null) {
                $masked[] = (string) $column->name;
            }
        }
        $open = static fn (array $names): array => array_values(array_filter(array_map(strval(...), $names), static fn (string $name): bool => ! in_array($name, $masked, true)));
        $see = $this->control !== 'no-see';
        $table = Table::make((string) $spec->id)->endpoint((string) $spec->endpoint)->title((string) $spec->title);
        foreach ($spec->columns as $column) {
            $name = (string) $column->name;
            $built = match ($column->type) {
                'text' => Column::text($name, isset($column->format) ? TextFormat::from((string) $column->format) : null),
                'badge' => Column::badge($name),
                'actions' => Column::actions($name),
                'drag_handle' => Column::dragHandle($name),
                default => throw new LogicException("the workbench builds no `{$column->type}` columns yet"),
            };
            if (is_string($column->title ?? null)) {
                $built->title($column->title);
            }
            if (isset($column->sensitive)) {
                $built->sensitive();
            }
            if ($see && is_string($column->see ?? null)) {
                $built->can($column->see);
            }
            $mask = $this->maskedFor($column, $actor);
            if ($mask !== null) {
                $built->masked($mask);
                if ($this->can($actor, $column->sensitive->reveal ?? null)) {
                    $built->revealable();
                }
            } else {
                if (($column->sortable ?? false) === true) {
                    $built->sortable();
                }
                if (($column->filterable ?? false) === true) {
                    $built->filterable();
                }
                if (($column->searchable ?? false) === true) {
                    $built->searchable();
                }
            }
            $table->column($built);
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
            $built = Search::fields(...$open($search->fields ?? []));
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
        if (($spec->selectable ?? false) === true) {
            $table->selectable();
        }
        foreach ($spec->commands ?? [] as $command) {
            $built = match ([$command->scope, $command->kind]) {
                ['row', 'action'] => Command::rowAction((string) $command->key, (string) $command->title),
                ['bulk', 'action'] => Command::bulk((string) $command->key, (string) $command->title),
                default => throw new LogicException('the workbench builds row and bulk actions only'),
            };
            if (is_string($command->ability ?? null)) {
                $built->can($command->ability);
            }
            $table->command($built);
        }

        return $table->authorize($actor->abilities);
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
            $query = Tables::query($request, $table);
        } catch (InvalidTableQuery $error) {
            if ($this->control !== 'drops-invalid') {
                throw $error;
            }
            $query = $error->filters->query;
        }
        $listed = array_values(array_filter($all, fn (array $row): bool => $this->matches($table, $query, $row)));
        foreach (array_reverse($query->sort) as $sort) {
            $source = ($column = $this->column($sort->key)) === null ? $sort->key : self::source($column);
            usort($listed, static fn (array $a, array $b): int => ($sort->descending ? -1 : 1) * self::compare($a[$source] ?? null, $b[$source] ?? null));
        }
        if ($this->control === 'sorts-masked') {
            $listed = $this->sortedPastQuery($request, $actor, $listed);
        }
        $total = count($listed);
        $buttons = $table->rowButtonKeys();
        $rows = [];
        foreach (array_slice($listed, $query->offset(), $query->perPage) as $record) {
            $row = $this->cells($table, $actor, $record);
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
        if ($table->hasSelection()) {
            $data->selection($this->storedSelection($request, $table, $actor)->selection($total));
        }
        if (Client::of($request) !== Client::Json) {
            $page = Page::table($table, $table->visibleData($data));

            return Pages::render($this->control === 'no-query-errors' ? $page : $page->queryErrors($query))->toResponse($request);
        }

        return new JsonResponse($table->visibleData($data));
    }

    /**
     * Whether `$row` meets the applied filters and search. The search reads the fields of the
     * actor's own table (a masked or hidden column is not among them), never the declaration.
     *
     * @param  array<string, int|string|null>  $row
     */
    private function matches(Table $table, TableQuery $query, array $row): bool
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
        $term = trim($query->search->term);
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
    private function cells(Table $table, CaseActor $actor, array $record): Row
    {
        $key = $record[(string) $this->case->input->resource->key] ?? null;
        $row = Row::of(is_int($key) ? $key : throw new LogicException('the workbench lists integer keys only'));
        $sent = array_map(static fn (Column $column): string => $column->name, array_filter($table->columns(), static fn (Column $column): bool => $column->isSent()));
        foreach ($this->spec()->columns as $column) {
            $name = (string) $column->name;
            if (! in_array($name, $sent, true) || in_array($column->type, ['actions', 'drag_handle'], true)) {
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
        if (preg_match('/^\+1(\d{3})(\d{3})(\d{4})$/D', $number, $nanp) === 1) {
            [$country, $formatted] = ['US', "+1 {$nanp[1]} {$nanp[2]} {$nanp[3]}"];
        } elseif (preg_match('/^\+380(\d{2})(\d{3})(\d{4})$/D', $number, $ua) === 1) {
            [$country, $formatted] = ['UA', "+380 {$ua[1]} {$ua[2]} {$ua[3]}"];
        } else {
            throw new LogicException("the workbench formats no {$number}");
        }

        return Cell::of(new Phone($number, $country))->format(TextFormat::Phone)->formatted($formatted);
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

    /** The case resource's rows in the actor's scope, as the call endpoints reach them. */
    private function scope(CaseActor $actor): Scope
    {
        return BuilderScope::over(fn () => $this->app->scoped($this->case->input, $actor), (string) $this->case->input->resource->key);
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
        [$reorder, $rows] = Calls::reorder($request, $table, $this->scope($actor));
        $ability = $this->spec()->reorder->ability ?? null;
        if (is_string($ability) && ! $this->can($actor, $ability)) {
            abort(403);
        }
        throw new LogicException('the workbench moves no rows yet ('.$reorder->op.', '.count($rows).' rows)');
    }
}
