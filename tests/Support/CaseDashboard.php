<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use LogicException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\Chart\ChartData;
use Xite\Xitekit\Core\Chart\ChartKind;
use Xite\Xitekit\Core\Chart\ChartWidgetResponse;
use Xite\Xitekit\Core\Dashboard\ChartWidget;
use Xite\Xitekit\Core\Dashboard\Dashboard;
use Xite\Xitekit\Core\Dashboard\StatContent;
use Xite\Xitekit\Core\Dashboard\StatWidget;
use Xite\Xitekit\Core\Dashboard\TableWidgetResponse;
use Xite\Xitekit\Core\Dashboard\Widget;
use Xite\Xitekit\Core\Money\Money;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Core\Table\Cell;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\ColumnType;
use Xite\Xitekit\Core\Table\Command;
use Xite\Xitekit\Core\Table\Row;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableData;
use Xite\Xitekit\Core\Table\TableFeatures;
use Xite\Xitekit\Core\Table\TextFormat;
use Xite\Xitekit\Laravel\Answers;
use Xite\Xitekit\Laravel\Calls;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\TableOrder;
use Xite\Xitekit\Laravel\Tables;
use Xite\Xitekit\Testing\Cases\CaseActor;
use Xite\Xitekit\Testing\Cases\ResourceCase;

/**
 * The case dashboard (`input.dashboard`): its page, the lazy widgets' answers and the table
 * widgets' reorder endpoints, every figure and row read inside the actor's scope.
 *
 * Controls: `no-see` (no widget or command gate), `unscoped` (no scope), `widgets-ignore-columns`
 * (figures over columns the actor may not see), `figures-cached-privately`, `widgets-extend`,
 * `reorder-always-on`, `ability-first`, `no-idle`, `distinct-404`, `fixed-request-id`.
 */
final readonly class CaseDashboard
{
    public function __construct(private CaseApp $app, private ResourceCase $case, private ?string $control) {}

    public function register(): void
    {
        $input = $this->case->input;
        $board = $input->dashboard;
        $idle = $input->idleSession ?? null;
        if ($idle instanceof stdClass && $this->control !== 'no-idle') {
            $passive = [];
            foreach ($board->widgets as $widget) {
                // Refreshes only: loading a table widget's page is the actor's own action.
                if (is_string($widget->url ?? null) && isset($widget->refreshMs)) {
                    $passive[] = $widget->url;
                }
            }
            config(['xitekit.idle' => ['minutes' => (int) $idle->minutes, 'login' => (string) $idle->login,
                'passive_paths' => $this->control === 'widgets-extend' ? [] : $passive]]);
        }
        (new CaseOwnerForms($this->app, $this->case, $this->control))->register();
        Route::middleware(['web', 'auth'])->get((string) $board->url, fn (Request $request): Response => $this->page($request));
        $first = (string) array_find($board->widgets, static fn (stdClass $widget): bool => isset($widget->url))?->url;
        if ($this->control === 'distinct-404') {
            Route::middleware(['web', 'auth'])->get($first.'-gone', static fn () => new JsonResponse(['message' => 'Widget gone.'], 404));
        }
        if ($this->control === 'fixed-request-id') {
            $gone = static fn () => (new JsonResponse(['message' => 'Not Found'], 404))->header('X-Request-Id', 'case-fixed-request');
            Route::middleware(['web', 'auth'])->get($first.'-gone', $gone);
            Route::middleware(['web', 'auth'])->get('/_xk/dashboard/other/nothing', $gone);
        }
        foreach ($board->widgets as $widget) {
            if (is_string($widget->url ?? null)) {
                Route::middleware(['web', 'auth'])->get($widget->url, fn (Request $request): Response => $this->widget($request, $widget));
            }
            if ($widget->type === 'table') {
                Route::middleware(['web', 'auth'])->post($widget->endpoint.'/reorder', fn (Request $request): Response => $this->reorder($request, $widget));
            }
        }
    }

    private function actor(Request $request): CaseActor
    {
        return $this->app->actorOf($request) ?? abort(403);
    }

    private function can(CaseActor $actor, mixed $ability): bool
    {
        return ! is_string($ability) || in_array($ability, $actor->abilities, true);
    }

    /** Whether the actor may see the widget: its `see`, unless the `no-see` control drops gates. */
    private function sees(CaseActor $actor, stdClass $widget): bool
    {
        return $this->control === 'no-see' || $this->can($actor, $widget->see ?? null);
    }

    /** `GET {dashboard.url}`: gated widgets and commands absent, embedded figures in scope. */
    private function page(Request $request): Response
    {
        $actor = $this->actor($request);
        $board = $this->case->input->dashboard;
        $dashboard = Dashboard::make((string) $board->id)->title((string) $board->title)->grid((int) $board->grid->cols);
        foreach ($board->buttons ?? [] as $button) {
            $dashboard->button($this->command($button));
        }
        foreach ($board->widgets as $widget) {
            if (! $this->columnsVisible($actor, $widget)) {
                continue;
            }
            $built = match (true) {
                $widget->type === 'stat' && ! isset($widget->url) => $this->sees($actor, $widget)
                    ? Widget::statContent((string) $widget->id, (string) $widget->label, $this->statFigure($actor, $widget->value))
                    : null,
                $widget->type === 'stat' => Widget::lazyStat((string) $widget->id, (string) $widget->label, (string) $widget->url),
                $widget->type === 'chart' => Widget::lazyChart((string) $widget->id, (string) $widget->title, ChartKind::from((string) $widget->chart), (string) $widget->url),
                $widget->type === 'table' => $this->lazyTable($widget),
                default => throw new LogicException("the workbench builds no `{$widget->type}` widget"),
            };
            if ($built === null) {
                continue;
            }
            if (isset($widget->span)) {
                $built->span((int) $widget->span);
            }
            if (isset($widget->refreshMs)) {
                $built = match (true) {
                    $built instanceof StatWidget, $built instanceof ChartWidget => $built->refreshMs((int) $widget->refreshMs),
                    default => throw new LogicException("the workbench refreshes no `{$widget->type}` widget"),
                };
            }
            if ($this->control !== 'no-see' && is_string($widget->see ?? null)) {
                $built->can($widget->see);
            }
            $dashboard->widget($built);
        }

        return Pages::render(Page::dashboard($dashboard->authorize($actor->abilities)))->toResponse($request);
    }

    private function command(stdClass $button): Command
    {
        $wire = $button->button;
        if ($wire->kind === 'link') {
            $command = Command::link((string) $wire->key, (string) $wire->title, (string) $wire->href)
                ->iconFromPayload(is_string($wire->icon ?? null) ? $wire->icon : null);
            if (is_string($button->see ?? null) && $this->control !== 'no-see') {
                $command->can($button->see);
            }

            return $command;
        }
        if ($this->control === 'no-see') {
            unset($button->see);
        }

        return CaseOwnerForms::command($button);
    }

    private function lazyTable(stdClass $widget): Widget
    {
        $built = Widget::lazyTable((string) $widget->id, (string) $widget->url)->title((string) $widget->title);
        $features = $this->features($widget);

        return $features === null ? $built : $built->features($features);
    }

    /**
     * The features a table widget enables, the same on the page and in its answer: `reorder`
     * only through `reorderFor()` (the `reorder-always-on` control switches it on regardless).
     */
    private function features(stdClass $widget): ?TableFeatures
    {
        if ($this->control === 'reorder-always-on') {
            return new TableFeatures(reorder: true);
        }
        if (($widget->features->reorder ?? false) !== true) {
            return null;
        }

        return (new TableFeatures)->reorderFor($this->widgetTable($widget), (string) $this->case->input->table->reorder->column);
    }

    /**
     * D78 item 8, D167: whether the actor may see, unmasked, every table column the widget's
     * figures read (its `groupBy`, `where` and summed columns). A column that is no table
     * column (the scope or key a figure filters on) has no gate to inherit.
     */
    private function columnsVisible(CaseActor $actor, stdClass $widget): bool
    {
        if ($this->control === 'widgets-ignore-columns') {
            return true;
        }
        $read = [$widget->groupBy->column ?? null, $widget->value->column ?? null];
        foreach ($widget->value->where ?? [] as $where) {
            $read[] = $where->column;
        }
        foreach ($this->case->input->table->columns ?? [] as $column) {
            if (! in_array($column->name, $read, true)) {
                continue;
            }
            if (! $this->can($actor, $column->see ?? null)
                || isset($column->sensitive) && ! (is_string($column->sensitive->unmask ?? null) && $this->can($actor, $column->sensitive->unmask))) {
                return false;
            }
        }

        return true;
    }

    /**
     * `GET {widget.url}`: `403` for a widget the actor may not see (a URL on the wire is no
     * grant) or whose figures read a column hidden from them, then the figures in scope.
     */
    private function widget(Request $request, stdClass $widget): Response
    {
        $actor = $this->actor($request);
        if (! $this->sees($actor, $widget) || ! $this->columnsVisible($actor, $widget)) {
            abort(403);
        }
        if ($widget->type === 'table') {
            return Answers::tableWidget($this->tableAnswer($request, $actor, $widget));
        }
        $answer = $widget->type === 'stat' ? $this->statFigure($actor, $widget->value) : $this->chartFigure($actor, $widget);
        if ($this->control === 'widgets-extend') {
            // An app that writes its own widget answer and lists no passive path.
            return ExactHeaderBag::cacheControl(new JsonResponse($answer->toArray()), 'no-store');
        }
        $response = Answers::widget($request, $answer);
        if ($this->control === 'figures-cached-privately') {
            ExactHeaderBag::cacheControl($response, 'private, max-age=59');
        }

        return $response;
    }

    /** The rows of the case resource in the actor's scope that meet `$where`. */
    private function rows(CaseActor $actor, mixed $where): Builder
    {
        $rows = $this->app->scoped($this->case->input, $actor);
        foreach (is_array($where) ? $where : [] as $condition) {
            $rows->whereIn((string) $condition->column, $condition->in);
        }

        return $rows;
    }

    /** An embedded or lazy stat's figure: `count`, or `sum` of a decimal column in one currency. */
    private function statFigure(CaseActor $actor, stdClass $value): StatContent
    {
        $rows = $this->rows($actor, $value->where ?? null);

        return match ($value->fn) {
            'count' => StatContent::number($rows->count()),
            'sum' => StatContent::number(Money::of(array_reduce(
                $rows->pluck((string) $value->column)->all(),
                static fn (BigDecimal $total, mixed $amount): BigDecimal => $total->plus(BigDecimal::of(is_string($amount) ? $amount : throw new LogicException('a sum over a non-text amount'))),
                BigDecimal::zero(),
            ), (string) $value->currency)),
            default => throw new LogicException("the workbench computes no `{$value->fn}` figure"),
        };
    }

    private function chartFigure(CaseActor $actor, stdClass $widget): ChartWidgetResponse
    {
        $column = (string) $widget->groupBy->column;
        $counts = $this->rows($actor, null)->groupBy($column)->select($column.' as label')->selectRaw('count(*) as figure')->pluck('figure', 'label');
        $labels = array_map(strval(...), $widget->groupBy->values);
        $values = array_map(static fn (string $label): int => (int) ($counts[$label] ?? 0), $labels);

        return ChartWidgetResponse::of(ChartKind::from((string) $widget->chart),
            ChartData::categories($labels)->values((string) $widget->series->key, (string) $widget->series->label, $values));
    }

    /**
     * The table a table widget answers: the case table's plain columns (no `see`, not
     * sensitive) under the widget's own id and endpoint (D17), sortable rows when the widget
     * enables `reorder`, as declared for the resource whoever asks (D93). `$endpoint` is the
     * widget's endpoint with its placeholders filled (a detail page's widget).
     */
    public function widgetTable(stdClass $widget, ?string $endpoint = null): Table
    {
        $spec = $this->case->input->table;
        $table = Table::make((string) ($widget->tableId ?? $widget->id))->endpoint($endpoint ?? (string) $widget->endpoint)->title((string) $spec->title);
        foreach ($spec->columns as $column) {
            if (isset($column->see) || isset($column->sensitive)) {
                continue;
            }
            $built = $column->type === 'drag_handle'
                ? Column::dragHandle((string) $column->name)
                : Column::text((string) $column->name, isset($column->format) ? TextFormat::from((string) $column->format) : null);
            if (is_string($column->title ?? null)) {
                $built->title($column->title);
            }
            if (($column->sortable ?? false) === true) {
                $built->sortable();
            }
            $table->column($built);
        }
        $table->sort((string) $spec->sort->default, ...array_map(strval(...), $spec->sort->allowed));
        if (($widget->features->reorder ?? false) === true) {
            $table->sortableRowsBy((string) $spec->reorder->column);
        }

        return $table->perPage((int) $spec->perPage);
    }

    /** A lazy table widget's page: its features switch nothing on, so every parameter is ignored. */
    private function tableAnswer(Request $request, CaseActor $actor, stdClass $widget): TableWidgetResponse
    {
        $table = $this->widgetTable($widget);
        $query = Tables::widgetQuery($request, $table, $this->features($widget));
        $key = (string) $this->case->input->resource->key;
        $rows = $this->rows($actor, null);
        $total = (clone $rows)->count();
        $listed = [];
        foreach (TableOrder::apply($rows, $query, $table, $key)->forPage($query->page, $query->perPage)->get() as $record) {
            $id = $record->{$key};
            $row = Row::of(is_int($id) ? $id : throw new LogicException('the workbench lists integer keys only'));
            foreach ($table->columns() as $column) {
                if ($column->type !== ColumnType::DragHandle && property_exists($record, $column->name)) {
                    $stored = $record->{$column->name};
                    $row->cell($column->name, $stored === null ? Cell::null() : Cell::of(is_int($stored) ? $stored : (string) $stored));
                }
            }
            $listed[] = $row;
        }

        return TableWidgetResponse::of($table, TableData::of($listed, $query->meta($total)));
    }

    /**
     * `POST {widget.endpoint}/reorder` (D92, D136): checked like a page table's reorder (`400`s,
     * `404` without `sortableRows`, `404` for the whole call when a key is outside the scope),
     * then the widget's `see` and the reorder ability (`403`), then the rows moved in scope.
     */
    private function reorder(Request $request, stdClass $widget): Response
    {
        $actor = $this->actor($request);
        $tables = new CaseTables($this->app, $this->case, $this->control);
        $refused = ! $this->sees($actor, $widget) || ! $this->can($actor, $this->case->input->table->reorder->ability ?? null);
        // `ability-first`: an app that refuses before reaching the keys, telling which exist.
        if ($refused && $this->control === 'ability-first') {
            abort(403);
        }
        [$reorder] = Calls::reorder($request, $this->widgetTable($widget), $tables->scope($actor));
        if ($refused) {
            abort(403);
        }
        $tables->moveRows($actor, $reorder);

        return response()->noContent();
    }
}
