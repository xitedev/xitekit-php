<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\Badge;
use Xite\Xitekit\Core\Chart\ChartData;
use Xite\Xitekit\Core\Chart\ChartHeight;
use Xite\Xitekit\Core\Chart\ChartKind;
use Xite\Xitekit\Core\Chart\TimeAxis;
use Xite\Xitekit\Core\Chart\ValueFormat;
use Xite\Xitekit\Core\Chart\XType;
use Xite\Xitekit\Core\Chart\XUnit;
use Xite\Xitekit\Core\Chart\YScale;
use Xite\Xitekit\Core\Dashboard\Dashboard;
use Xite\Xitekit\Core\Dashboard\Direction;
use Xite\Xitekit\Core\Dashboard\ListItem;
use Xite\Xitekit\Core\Dashboard\ListWidgetResponse;
use Xite\Xitekit\Core\Dashboard\ProgressReading;
use Xite\Xitekit\Core\Dashboard\StatContent;
use Xite\Xitekit\Core\Dashboard\StatDelta;
use Xite\Xitekit\Core\Dashboard\StatLink;
use Xite\Xitekit\Core\Dashboard\StatValueType;
use Xite\Xitekit\Core\Dashboard\StatWidget;
use Xite\Xitekit\Core\Dashboard\TableWidgetResponse;
use Xite\Xitekit\Core\Dashboard\Tone;
use Xite\Xitekit\Core\Dashboard\Widget;
use Xite\Xitekit\Core\FormRef;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Money\Money;
use Xite\Xitekit\Core\Table\Cell;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Command;
use Xite\Xitekit\Core\Table\Row;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableData;
use Xite\Xitekit\Core\Table\TableFeatures;
use Xite\Xitekit\Core\Table\TableMeta;
use Xite\Xitekit\Core\Table\TextFormat;
use Xite\Xitekit\Tests\Support\Spec;

/** A widget as the client reads it, checked against `$defs/$def`. */
function dbWidget(Widget $widget, string $def): mixed
{
    $value = CanonicalJson::decode(CanonicalJson::encode($widget->toWire()));
    expect(Spec::errors('dashboard', $def, $value))->toBe([]);

    return $value;
}

/** A page as the client reads it, checked against the schema. */
function dbPage(Dashboard $dashboard): mixed
{
    $value = CanonicalJson::decode(CanonicalJson::encode($dashboard->toArray()));
    expect(Spec::errors('dashboard', null, $value))->toBe([]);

    return $value;
}

/** A lazy answer as the client reads it, checked against `$defs/$def`. */
function dbAnswer(JsonSerializable $answer, string $def): mixed
{
    $value = CanonicalJson::decode(CanonicalJson::encode($answer));
    expect(Spec::errors('dashboard', $def, $value))->toBe([]);

    return $value;
}

function dbRecentOrders(): Table
{
    return Table::make('admin.dashboard.recent-orders')
        ->title('Recent orders')
        ->endpoint('/_xk/table/admin.dashboard.recent-orders')
        ->perPage(5)
        ->column(
            Column::text('id', TextFormat::Id)->title('ID'),
            Column::text('number')->title('Number'),
            Column::badge('status')->title('Status'),
            Column::text('total', TextFormat::Money)->title('Total'),
        );
}

/** The recent orders with a `cost` cell for a gated `cost` column. */
function dbCostlyRows(): TableData
{
    $rows = array_map(static fn (int $id): Row => Row::of($id)
        ->cell('id', Cell::of($id))
        ->cell('number', Cell::of(sprintf('ORD-%04d', $id)))
        ->cell('status', Cell::of('paid')->text('Paid')->color('success'))
        ->cell('total', Cell::money(Money::of('1', 'USD'), '$1.00'))
        ->cell('cost', Cell::of('9')), [42, 41]);

    return TableData::of($rows, TableMeta::paginate(1, 5, 2));
}

function dbRecentRows(): TableData
{
    $row = static fn (int $id, string $status, string $text, string $color, string $total, string $formatted): Row => Row::of($id)
        ->cell('id', Cell::of($id))
        ->cell('number', Cell::of(sprintf('ORD-%04d', $id)))
        ->cell('status', Cell::of($status)->text($text)->color($color))
        ->cell('total', Cell::money(Money::of($total, 'USD'), $formatted));

    return TableData::of(
        [$row(42, 'paid', 'Paid', 'success', '120.00', '$120.00'), $row(41, 'pending', 'Pending', 'warning', '75.50', '$75.50')],
        TableMeta::paginate(1, 5, 2)->sort('-id'),
    );
}

describe('stats', function (): void {
    it('rebuilds the stat fixtures', function (string $file, Closure $build): void {
        expect(dbWidget($build(), 'stat'))->toEqual(Spec::json("fixtures/dashboard/defs/stat/valid/{$file}.json"));
    })->with([
        'badge' => ['badge', fn () => Widget::statContent('sync-status', 'Sync status', StatContent::badge(Badge::of('Healthy', 'success')))],
        'date-null' => ['date-null', fn () => Widget::statContent('last-refund', 'Last refund', StatContent::none(StatValueType::Date))],
        'date' => ['date', fn () => Widget::statContent('last-order', 'Last order', StatContent::date(new DateTimeImmutable('2026-12-01 18:00')))->icon('i-heroicons-calendar')->href('/admin/orders?sort=-created_at')],
        'datetime' => ['datetime', fn () => Widget::statContent('last-import', 'Last import', StatContent::datetime(new DateTimeImmutable('2026-12-04T10:30:00+02:00')))],
        'decimal' => ['decimal', fn () => Widget::stat('conversion', 'Conversion rate', '3.750')->delta(StatDelta::change('0.5')->percent())],
        'delta label' => ['delta-label', fn () => Widget::stat('conversion', 'Conversion rate', '3.75')->delta(StatDelta::up('0.5')->percent()->label('vs last month'))],
        'delta label max' => ['delta-label-max', fn () => Widget::stat('conversion', 'Conversion rate', '3.75')->delta(StatDelta::up('0.5')->percent()->label(str_repeat('x', 60)))],
        'flat non-zero' => ['flat-nonzero', fn () => Widget::stat('visits', 'Visits', 5120)->delta(StatDelta::flat('0.1')->percent())],
        'max safe' => ['integer-max-safe', fn () => Widget::stat('events', 'Events', 9007199254740991)],
        'lazy datetime' => ['lazy-datetime', fn () => Widget::lazyStat('last-sign-in', 'Last sign-in', '/_xk/dashboard/admin.dashboard/widgets/last-sign-in', StatValueType::Datetime)],
        'live min' => ['lazy-live-bounds', fn () => Widget::lazyStat('queue-depth', 'Requests in queue', '/_xk/dashboard/admin.dashboard/widgets/queue-depth')->refreshMs(15000)],
        'live max' => ['lazy-live-max', fn () => Widget::lazyStat('queue-depth', 'Requests in queue', '/_xk/dashboard/admin.dashboard/widgets/queue-depth')->refreshMs(3600000)],
        'lazy' => ['lazy', fn () => Widget::lazyStat('revenue-year', 'Revenue this year', '/_xk/dashboard/admin.dashboard/widgets/revenue-year')->span(3)],
        'link' => ['link', fn () => Widget::statContent('latest-invoice', 'Latest invoice', StatContent::link(StatLink::of('INV-0042', '/admin/invoices/42')))],
        'money percent delta' => ['money-delta-percent', fn () => Widget::stat('revenue', 'Revenue', Money::of('10250', 'USD'))->delta(StatDelta::up(3)->percent()->tone(Tone::Success))],
        'jpy delta' => ['money-jpy-delta', fn () => Widget::stat('revenue-jpy', 'Revenue (JPY)', Money::of(1200, 'JPY'))->delta(StatDelta::up(300))],
        'money delta' => ['money', fn () => Widget::stat('revenue', 'Revenue', Money::of('10250', 'USD'))->delta(StatDelta::change(-430)->tone(Tone::Danger))->span(3)],
        'negative' => ['negative-integer', fn () => Widget::stat('net-signups', 'Net sign-ups', -12)->delta(StatDelta::down(15)->tone(Tone::Danger))],
        'text' => ['text', fn () => Widget::statContent('plan', 'Plan', StatContent::text('Business annual'))],
    ]);

    it('rebuilds the lazy stat answers', function (string $file, StatContent $answer): void {
        expect(dbAnswer($answer, 'statWidgetResponse'))->toEqual(Spec::json("fixtures/dashboard/defs/statWidgetResponse/valid/{$file}.json"));
    })->with([
        'badge' => ['badge', StatContent::badge(Badge::of('Healthy', 'success'))],
        'date-null' => ['date-null', StatContent::none(StatValueType::Date)],
        'datetime' => ['datetime', StatContent::datetime('2026-12-04T08:30:00Z')],
        'delta-label' => ['delta-label', StatContent::number('3.75')->delta(StatDelta::down('0.5')->percent()->tone(Tone::Danger)->label('vs same day last week'))],
        'integer' => ['integer', StatContent::number(42)],
        'money' => ['money', StatContent::number(Money::of('125400', 'USD'))->delta(StatDelta::up('12.5')->percent()->tone(Tone::Success))],
    ]);

    it('refuses values outside the rules', function (Closure $build): void {
        expect($build)->toThrow(InvalidArgumentException::class);
    })->with([
        'money off scale' => [fn () => StatContent::number(Money::withPrecision('1.5', 'USD', 4))],
        'unsafe integer' => [fn () => StatContent::number('9007199254740992')],
        'not a number' => [fn () => StatContent::number('1e3x')],
        'long text' => [fn () => StatContent::text(str_repeat('x', 121))],
        'empty text' => [fn () => StatContent::text('')],
        'bad date' => [fn () => StatContent::date('2026-02-30')],
        'offset instant' => [fn () => StatContent::datetime('2026-12-04T08:30:00+02:00')],
        'delta on text' => [fn () => StatContent::text('x')->delta(StatDelta::up(1))],
        'negative delta' => [fn () => StatDelta::of(-1, Direction::Up)],
        'zero up' => [fn () => StatDelta::up(0)],
        'blank label' => [fn () => StatDelta::up(1)->label("\u{FEFF} ")],
        'label break' => [fn () => StatDelta::up(1)->label("vs\u{2028}last")],
        'long label' => [fn () => StatDelta::up(1)->label(str_repeat('x', 61))],
        'href on link stat' => [fn () => Widget::statContent('a', 'A', StatContent::link(StatLink::of('x', '/x')))->href('/y')],
        'absolute link' => [fn () => StatLink::of('x', 'https://example.test/')],
        'refresh in page' => [fn () => Widget::stat('a', 'A', 1)->refreshMs(30000)],
        'refresh too fast' => [fn () => Widget::lazyStat('a', 'A', '/_xk/a')->refreshMs(14999)],
        'delta on lazy' => [fn () => Widget::lazyStat('a', 'A', '/_xk/a')->delta(StatDelta::up(1))],
        'empty label' => [fn () => Widget::stat('a', '', 1)],
        'bad id' => [fn () => Widget::stat('A b', 'A', 1)],
        'span 13' => [fn () => Widget::stat('a', 'A', 1)->span(13)],
        'long badge' => [fn () => Badge::of(str_repeat('x', 33))],
    ]);

    it('refuses widget urls outside /_xk/', function (string $url): void {
        expect(Widget::isUrl($url))->toBeFalse()
            ->and(fn () => Widget::lazyStat('a', 'A', $url))->toThrow(InvalidArgumentException::class);
    })->with(['/admin/x', '/_xk/../logout', '/_xk/a/./b', '/_xk//a', '/_xk/%2e%2e', '/_xk/a?b=1', '/_xk/a#b', '/_xk/a\\b', 'https://example.test/_xk/a', '/_xk/_a', "/_xk/a\t"]);

    it('sends a money delta at the currency scale, a percent delta as a figure', function (): void {
        $wire = dbAnswer(StatContent::number(Money::of(5, 'USD'))->delta(StatDelta::up('1.5')), 'statWidgetResponse');
        expect($wire->delta->value)->toBe('1.50')
            ->and(fn () => StatContent::number(Money::of(5, 'USD'))->delta(StatDelta::up('0.001'))->toArray())->toThrow(InvalidPayload::class);
    });
});

describe('lists and progress bars', function (): void {
    it('rebuilds the list and progress fixtures', function (string $def, string $file, Closure $build): void {
        expect(dbWidget($build(), $def))->toEqual(Spec::json("fixtures/dashboard/defs/{$def}/valid/{$file}.json"));
    })->with([
        'list' => ['list', 'embedded', fn () => Widget::list('latest-orders', 'Latest orders', [
            ListItem::make('Order A-1042')->description('Acme Ltd')->value(StatContent::number(Money::of('129.9', 'USD')))->icon('i-lucide-receipt')->href('/orders/1042'),
            ListItem::make('Sync')->value(StatContent::badge(Badge::of('Healthy', 'success'))),
            ListItem::make('Order A-1041'),
        ])],
        'empty list' => ['list', 'empty', fn () => Widget::list('latest-orders', 'Latest orders', [])],
        'max items' => ['list', 'max-items', fn () => Widget::list('latest-orders', 'Latest orders', array_map(static fn (int $i): ListItem => ListItem::make("Row {$i}"), range(0, 49)))],
        'lazy list' => ['list', 'lazy-live', fn () => Widget::lazyList('latest-orders', 'Latest orders', '/_xk/widgets/latest-orders')->refreshMs(60000)->span(6)],
        'decimal' => ['progress', 'decimal', fn () => Widget::progress('onboarding', 'Onboarding', '12.50', 100)],
        'full' => ['progress', 'full', fn () => Widget::progress('onboarding', 'Onboarding', 5, 5)->tone(Tone::Success)],
        'integers' => ['progress', 'integers', fn () => Widget::progress('onboarding', 'Onboarding', 3, 5)->valueText('3 of 5 steps')->tone(Tone::Info)->href('/onboarding')],
        'lazy progress' => ['progress', 'lazy-live', fn () => Widget::lazyProgress('onboarding', 'Onboarding', '/_xk/widgets/onboarding')->refreshMs(15000)],
        'zero' => ['progress', 'zero', fn () => Widget::progress('onboarding', 'Onboarding', 0, 1)],
    ]);

    it('rebuilds the lazy answers', function (): void {
        expect(dbAnswer(ListWidgetResponse::of([ListItem::make('Order A-1042')->value(StatContent::number(Money::of('129.90', 'USD')))]), 'listWidgetResponse'))
            ->toEqual(Spec::json('fixtures/dashboard/defs/listWidgetResponse/valid/items.json'))
            ->and(dbAnswer(ProgressReading::of(2, 4)->valueText('2 of 4')->tone(Tone::Warning), 'progressWidgetResponse'))
            ->toEqual(Spec::json('fixtures/dashboard/defs/progressWidgetResponse/valid/answer.json'));
    });

    it('leaves out rows the actor may not see and caps what is sent', function (): void {
        $answer = ListWidgetResponse::of([
            ListItem::make('Open')->can('orders.view'),
            ListItem::make('Cost')->can('orders.cost'),
            ListItem::make('Hidden')->visibleIf(false),
        ]);
        expect(fn () => $answer->toArray())->toThrow(UnresolvedPermission::class);
        $labels = array_map(static fn (object $item): string => $item->label, dbAnswer($answer->authorize(['orders.view']), 'listWidgetResponse')->items);
        expect($labels)->toBe(['Open'])
            ->and(dbAnswer($answer->authorize(['orders.view', 'orders.cost']), 'listWidgetResponse')->items)->toHaveCount(2);

        $rows = array_map(static fn (int $i): ListItem => ListItem::make("Row {$i}"), range(0, 50));
        expect(fn () => ListWidgetResponse::of($rows)->toArray())->toThrow(InvalidPayload::class, 'at most 50');
        $rows[] = ListItem::make('extra')->visibleIf(false);
        $rows[0]->visibleIf(false);
        expect(dbAnswer(ListWidgetResponse::of($rows), 'listWidgetResponse')->items)->toHaveCount(50);
    });

    it('refuses rows and readings outside the rules', function (Closure $build): void {
        expect($build)->toThrow(InvalidArgumentException::class);
    })->with([
        'row delta' => [fn () => ListItem::make('a')->value(StatContent::number(1)->delta(StatDelta::up(1)))],
        'link row href' => [fn () => ListItem::make('a')->value(StatContent::link(StatLink::of('x', '/x')))->href('/y')],
        'href then link' => [fn () => ListItem::make('a')->href('/y')->value(StatContent::link(StatLink::of('x', '/x')))],
        'long label' => [fn () => ListItem::make(str_repeat('x', 201))],
        'long description' => [fn () => ListItem::make('a')->description(str_repeat('x', 501))],
        'negative' => [fn () => ProgressReading::of(-1, 5)],
        'zero max' => [fn () => ProgressReading::of(0, 0)],
        'over max' => [fn () => ProgressReading::of(6, 5)],
        'long reading' => [fn () => ProgressReading::of(1, 5)->valueText(str_repeat('x', 65))],
        'lazy tone' => [fn () => Widget::lazyProgress('a', 'A', '/_xk/a')->tone(Tone::Info)],
        'lazy text' => [fn () => Widget::lazyProgress('a', 'A', '/_xk/a')->valueText('1 of 2')],
        'list refresh in page' => [fn () => Widget::list('a', 'A', [])->refreshMs(30000)],
        'progress refresh in page' => [fn () => Widget::progress('a', 'A', 1, 2)->refreshMs(30000)],
    ]);
});

describe('charts', function (): void {
    it('rebuilds the chart fixtures', function (string $file, Closure $build): void {
        expect(dbWidget($build(), 'chart'))->toEqual(Spec::json("fixtures/dashboard/defs/chart/valid/{$file}.json"));
    })->with([
        'line' => ['line', fn () => Widget::chart('orders-trend', 'Orders', ChartKind::Line, ChartData::over(TimeAxis::months('2026-07-01', '2026-12-01'))
            ->seriesAt('orders', 'Orders', [['2026-07-01', 12], ['2026-08-01', 18], ['2026-09-01', '15.5'], ['2026-10-01', 22], ['2026-12-01', 30]])
            ->seriesAt('returns', 'Returns', [['2026-07-01', 1], ['2026-08-01', 2], ['2026-09-01', 0], ['2026-10-01', 3], ['2026-11-01', 1], ['2026-12-01', 2]])
            ->color('orders', 'primary')->color('returns', 'danger'))->yLabel('Orders')],
        'stacked area' => ['area-stacked', fn () => Widget::chart('traffic', 'Traffic', ChartKind::Area, ChartData::categories(['Mon', 'Tue', 'Wed'])
            ->values('web', 'Web', [120, 140, 90])->values('api', 'API', [60, 80, 70]))->stacked()],
        'gauge' => ['gauge', fn () => Widget::chart('coverage', 'Coverage', ChartKind::Gauge, ChartData::gauge('72.50', 0, 100))->valueFormat(ValueFormat::percent())],
        'lazy bounds' => ['lazy-live-y-bounds', fn () => Widget::lazyChart('live-requests', 'Requests', ChartKind::Line, '/_xk/dashboard/widgets/requests')
            ->timeAxis(XType::Datetime)->height(ChartHeight::Lg)->refreshMs(60000)->yMin(40)->yMax(46)],
        'scatter zero' => ['scatter-y-zero', fn () => Widget::chart('price-vs-stock-zero', 'Price vs stock', ChartKind::Scatter, ChartData::scatter()
            ->points('items', 'Items', [['19.9', 4], [25, 0], ['12.5', 13]]))->yScale(YScale::Zero)],
        'bar money' => ['bar-money', fn () => Widget::chart('revenue', 'Revenue', ChartKind::Bar, ChartData::categories(['Q1', 'Q2', 'Q3'])
            ->values('revenue', 'Revenue', ['1250.50', 1430, '980.25']))->valueFormat(ValueFormat::money('EUR')->decimals(2))->span(6)],
        'zero max' => ['line-zero-y-max', fn () => Widget::chart('load-percent', 'USD/UAH rate', ChartKind::Line, ChartData::categories(['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04'])
            ->values('usd', 'USD/UAH', ['41.52', '41.87', '42.10', '41.95']))->timeAxis(XType::Date)->valueFormat(ValueFormat::percent())->yScale(YScale::Zero)->yMax(100)],
    ]);

    it('takes the time unit from the data', function (): void {
        $widget = Widget::chart('a', 'A', ChartKind::Line, ChartData::over(TimeAxis::months('2026-07-01', '2026-09-01'))->values('n', 'N', [1, 2, 3]))->timeAxis(XType::Date);
        expect(dbWidget($widget, 'chart'))->xType->toBe('date')->xUnit->toBe('month');
    });

    it('refuses chart settings outside the rules', function (Closure $build): void {
        expect($build)->toThrow(InvalidArgumentException::class);
    })->with([
        'stacked pie' => [fn () => Widget::chart('a', 'A', ChartKind::Pie, ChartData::parts('n', 'N', ['x' => 1]))->stacked()],
        'xType on pie' => [fn () => Widget::chart('a', 'A', ChartKind::Pie, ChartData::parts('n', 'N', ['x' => 1]))->timeAxis(XType::Date)->toWire()],
        'hour on date' => [fn () => Widget::lazyChart('a', 'A', ChartKind::Line, '/_xk/a')->timeAxis(XType::Date, XUnit::Hour)->toWire()],
        'unit on category' => [fn () => Widget::lazyChart('a', 'A', ChartKind::Line, '/_xk/a')->timeAxis(XType::Category, XUnit::Day)->toWire()],
        'axis title on pie' => [fn () => Widget::chart('a', 'A', ChartKind::Pie, ChartData::parts('n', 'N', ['x' => 1]))->yLabel('Y')->toWire()],
        'yScale on bar' => [fn () => Widget::lazyChart('a', 'A', ChartKind::Bar, '/_xk/a')->yScale(YScale::Auto)->toWire()],
        'yScale on stacked line' => [fn () => Widget::lazyChart('a', 'A', ChartKind::Line, '/_xk/a')->stacked()->yMin(1)->toWire()],
        'yMin not below yMax' => [fn () => Widget::lazyChart('a', 'A', ChartKind::Line, '/_xk/a')->yMin(5)->yMax(5)->toWire()],
        'zero with yMin' => [fn () => Widget::lazyChart('a', 'A', ChartKind::Line, '/_xk/a')->yScale(YScale::Zero)->yMin(0)->toWire()],
        'zero with yMax below' => [fn () => Widget::lazyChart('a', 'A', ChartKind::Line, '/_xk/a')->yScale(YScale::Zero)->yMax(0)->toWire()],
        'axis disagrees' => [fn () => Widget::chart('a', 'A', ChartKind::Line, ChartData::over(TimeAxis::days('2026-12-01', '2026-12-02')))->timeAxis(XType::Datetime)->toWire()],
        'data misfit' => [fn () => Widget::chart('a', 'A', ChartKind::Pie, ChartData::gauge(1, 0, 2))->toWire()],
        'refresh in page' => [fn () => Widget::chart('a', 'A', ChartKind::Gauge, ChartData::gauge(1, 0, 2))->refreshMs(60000)],
        'single source' => [fn () => new StatWidget('a', 'A', null, null)],
        'long axis title' => [fn () => Widget::lazyChart('a', 'A', ChartKind::Line, '/_xk/a')->yLabel(str_repeat('y', 101))],
    ]);
});

describe('tables', function (): void {
    it('rebuilds the lazy table answer', function (): void {
        expect(dbAnswer(TableWidgetResponse::of(dbRecentOrders(), dbRecentRows()), 'tableWidgetResponse'))
            ->toEqual(Spec::json('fixtures/dashboard/defs/tableWidgetResponse/valid/recent-orders.json'));
    });

    it('allows only selection on an embedded widget', function (): void {
        $widget = Widget::table('recent', dbRecentOrders()->selectable(), dbRecentRows())->features(new TableFeatures(selection: true));
        expect(dbWidget($widget, 'table')->features)->toEqual((object) ['selection' => true])
            ->and(fn () => Widget::table('recent', dbRecentOrders(), dbRecentRows())->features(new TableFeatures(sort: true)))->toThrow(InvalidArgumentException::class, 'use a lazy widget')
            ->and(dbWidget(Widget::lazyTable('recent', '/_xk/w/recent')->features(new TableFeatures(pagination: true, history: true))->title('Recent'), 'table')->features)
            ->toEqual((object) ['pagination' => true, 'history' => true]);
    });

    it('switches reorder on only for a table that reorders by the column', function (): void {
        $sortable = fn (): Table => Table::make('admin.dashboard.sorted')->endpoint('/_xk/table/admin.dashboard.sorted')
            ->column(Column::dragHandle('handle'), Column::text('name'))->sort('position');
        $features = new TableFeatures(selection: true);
        expect($features->reorderFor($sortable()->sortableRowsBy('position'), 'position'))->toEqual(new TableFeatures(selection: true, reorder: true))
            ->and($features->reorderFor($sortable(), 'position')->reorder)->toBeFalse()
            ->and($features->reorderFor($sortable()->sortableRowsBy('position'), 'rank')->reorder)->toBeFalse()
            ->and((new TableFeatures(reorder: true))->reorderFor(dbRecentOrders(), 'position')->reorder)->toBeFalse()
            ->and($features->reorderFor($sortable()->sortableRowsBy('position')->sort('name'), 'position')->reorder)->toBeFalse()
            ->and($features->reorderFor(Table::make('admin.dashboard.sorted')->endpoint('/_xk/table/admin.dashboard.sorted')
                ->column(Column::text('name'))->sort('position')->sortableRowsBy('position'), 'position')->reorder)->toBeFalse();
    });

    it('refuses a history widget named after the page query', function (string $id): void {
        expect(fn () => Widget::lazyTable($id, '/_xk/w/a')->features(new TableFeatures(history: true)))->toThrow(InvalidArgumentException::class, 'D72');
    })->with(['filter', 'search', 'sort', 'page', 'strict']);
});

describe('dashboards', function (): void {
    it('rebuilds the page fixtures', function (string $file, Closure $build): void {
        expect(dbPage($build()))->toEqual(Spec::json("fixtures/dashboard/valid/{$file}.json"));
    })->with([
        'empty' => ['empty', fn () => Dashboard::make('admin.dashboard')],
        'no grid' => ['no-grid', fn () => Dashboard::make('admin.home')->widget(Widget::stat('orders-today', 'Orders today', 128)->span(12), Widget::stat('open-tickets', 'Open tickets', 7)->span(6))],
        'default span' => ['default-span', fn () => Dashboard::make('admin.dashboard')->title('Dashboard')->widget(
            Widget::stat('orders', 'Orders', 12),
            Widget::statContent('last-order', 'Last order', StatContent::date('2026-12-01')),
            Widget::lazyStat('revenue', 'Revenue', '/_xk/dashboard/admin.dashboard/widgets/revenue'),
            Widget::lazyTable('recent-orders', '/_xk/dashboard/admin.dashboard/widgets/recent-orders')->title('Recent orders'),
        )],
        'list and progress' => ['list-progress', fn () => Dashboard::make('admin.dashboard')->title('Dashboard')->grid(12)->widget(
            Widget::list('latest-orders', 'Latest orders', [ListItem::make('Order A-1042')->value(StatContent::number(Money::of('129.90', 'USD')))]),
            Widget::progress('onboarding', 'Onboarding', 1, 4),
            Widget::lazyList('top-sellers', 'Top sellers', '/_xk/widgets/top-sellers'),
            Widget::lazyProgress('sync', 'Sync', '/_xk/widgets/sync')->refreshMs(30000),
        )],
        'page buttons' => ['page-buttons', fn () => Dashboard::make('admin.dashboard')->title('Dashboard')->grid(12)
            ->button(
                Command::globalModal('invite', 'Invite member', FormRef::to('admin.invitations.form')->endpoint('/_xk/form/admin.invitations.form')->keyless())->icon('i-heroicons-user-plus'),
                Command::link('report', 'Open report', '/admin/reports/sales')->iconFromPayload(null),
            )
            ->widget(
                Widget::lazyStat('revenue-year', 'Revenue this year', '/_xk/dashboard/admin.dashboard/widgets/revenue-year')->icon('i-heroicons-banknotes')->span(4),
                Widget::lazyStat('last-sign-in', 'Last sign-in', '/_xk/dashboard/admin.dashboard/widgets/last-sign-in', StatValueType::Datetime)->span(4),
                Widget::lazyTable('recent-orders', '/_xk/dashboard/admin.dashboard/widgets/recent-orders')->title('Recent orders')->span(4),
            )],
    ]);

    it('leaves out widgets and commands the actor may not use', function (): void {
        $dashboard = Dashboard::make('admin.home')
            ->widget(Widget::stat('orders', 'Orders', 3), Widget::stat('revenue', 'Revenue', 9)->can('orders.revenue'), Widget::stat('debug', 'Debug', 1)->visibleIf(false))
            ->button(Command::link('report', 'Report', '/admin/report')->icon('i-lucide-zap')->can('reports.view'));
        expect(fn () => $dashboard->toArray())->toThrow(UnresolvedPermission::class);
        $ids = static fn (object $page): array => array_map(static fn (object $widget): string => $widget->id, $page->widgets);
        $guest = dbPage($dashboard->authorize([]));
        expect($ids($guest))->toBe(['orders'])->and(isset($guest->buttons))->toBeFalse();
        $full = dbPage($dashboard->authorize(['orders.revenue', 'reports.view']));
        expect($ids($full))->toBe(['orders', 'revenue'])->and($full->buttons)->toHaveCount(1)
            ->and($ids(dbPage($dashboard->authorize([]))))->toBe(['orders']);
    });

    it('authorizes the table and list rows inside widgets', function (): void {
        $table = dbRecentOrders();
        $table->column(Column::text('cost')->title('Cost')->can('orders.cost'));
        $dashboard = Dashboard::make('admin.home')->widget(
            Widget::table('recent', $table, dbCostlyRows()),
            Widget::list('latest', 'Latest', [ListItem::make('Secret')->can('orders.secret'), ListItem::make('Open')]),
        )->authorize([]);
        $page = dbPage($dashboard);
        $columns = array_map(static fn (object $column): string => $column->name, $page->widgets[0]->table->columns);
        expect($columns)->not->toContain('cost')
            ->and(array_map(static fn (object $row): bool => isset($row->cells->cost), $page->widgets[0]->data->rows))->toBe([false, false])
            ->and(array_map(static fn (object $item): string => $item->label, $page->widgets[1]->items))->toBe(['Open']);
        $full = dbPage($dashboard->authorize(['orders.cost', 'orders.secret']));
        expect($full->widgets[0]->data->rows[0]->cells->cost->v)->toBe('9')
            ->and($full->widgets[1]->items)->toHaveCount(2);
    });

    it('narrows the lazy table answer to the actor', function (): void {
        $table = dbRecentOrders();
        $table->column(Column::text('cost')->title('Cost')->can('orders.cost'));
        $answer = TableWidgetResponse::of($table, dbCostlyRows());
        expect(fn () => $answer->toArray())->toThrow(UnresolvedPermission::class);
        $table->authorize([]);
        $wire = dbAnswer($answer, 'tableWidgetResponse');
        expect(array_map(static fn (object $column): string => $column->name, $wire->table->columns))->not->toContain('cost')
            ->and(isset($wire->data->rows[0]->cells->cost))->toBeFalse();
    });

    it('fails on unresolved gates inside visible widgets only', function (): void {
        $table = dbRecentOrders();
        $table->column(Column::text('cost')->title('Cost')->can('orders.cost'));
        expect(fn () => Dashboard::make('a')->widget(Widget::table('t', $table, dbCostlyRows()))->toArray())->toThrow(UnresolvedPermission::class)
            ->and(fn () => Dashboard::make('a')->widget(Widget::list('l', 'L', [ListItem::make('x')->can('p')]))->toArray())->toThrow(UnresolvedPermission::class)
            ->and(fn () => Dashboard::make('a')->button(Command::link('r', 'R', '/r')->icon('i-lucide-zap')->can('p'))->toArray())->toThrow(UnresolvedPermission::class)
            ->and(dbPage(Dashboard::make('a')->widget(Widget::table('t', $table, dbCostlyRows())->visibleIf(false)))->widgets)->toBe([]);
    });

    it('fails on page rules', function (Closure $build, string $message): void {
        expect(fn () => $build()->toArray())->toThrow(InvalidPayload::class, $message);
    })->with([
        'duplicate widget' => [fn () => Dashboard::make('a')->widget(Widget::stat('x', 'X', 1), Widget::stat('x', 'Y', 2)), 'not unique'],
        'span past grid' => [fn () => Dashboard::make('a')->grid(2)->widget(Widget::stat('x', 'X', 1)->span(3)), 'exceeds'],
        'duplicate button' => [fn () => Dashboard::make('a')->button(Command::link('r', 'R', '/r')->icon('i-lucide-zap'), Command::link('r', 'S', '/s')->icon('i-lucide-zap')), 'D100'],
        'duplicate table id' => [fn () => Dashboard::make('a')->widget(Widget::table('x', dbRecentOrders(), dbRecentRows()), Widget::table('y', dbRecentOrders(), dbRecentRows())), 'not unique'],
        'chart misfit' => [fn () => Dashboard::make('a')->widget(Widget::lazyChart('c', 'C', ChartKind::Bar, '/_xk/c')->yScale(YScale::Auto)), 'widget `c`'],
    ]);

    it('takes only global link and modal commands', function (Closure $command): void {
        expect(fn () => Dashboard::make('a')->button($command()))->toThrow(InvalidArgumentException::class, 'D100');
    })->with([
        'action' => [fn () => Command::globalAction('run', 'Run')->icon('i-lucide-zap')],
        'row link' => [fn () => Command::rowLink('open', 'Open')->icon('i-lucide-zap')],
        'bulk' => [fn () => Command::bulk('archive', 'Archive')->icon('i-lucide-zap')],
    ]);

    it('caps page commands at 50', function (): void {
        $commands = array_map(static fn (int $i): Command => Command::link("c{$i}", "C {$i}", "/c/{$i}")->icon('i-lucide-zap'), range(1, 51));
        expect(fn () => Dashboard::make('a')->button(...$commands))->toThrow(InvalidArgumentException::class, 'at most 50');
    });

    it('keeps clones apart', function (Closure $build): void {
        $dashboard = $build();
        $copy = clone $dashboard;
        $dashboard->authorize(['p']);
        expect(fn () => $copy->toArray())->toThrow(UnresolvedPermission::class)
            ->and(fn () => $dashboard->toArray())->not->toThrow(UnresolvedPermission::class);
    })->with([
        'widget gate' => [fn () => Dashboard::make('a')->widget(Widget::stat('x', 'X', 1)->can('p'))],
        'table column' => [function () {
            $table = dbRecentOrders();
            $table->column(Column::text('cost')->title('Cost')->can('p'));

            return Dashboard::make('a')->widget(Widget::table('t', $table, dbCostlyRows()));
        }],
        'list row' => [fn () => Dashboard::make('a')->widget(Widget::list('l', 'L', [ListItem::make('x')->can('p')]))],
        'command' => [fn () => Dashboard::make('a')->button(Command::link('r', 'R', '/r')->icon('i-lucide-zap')->can('p'))],
    ]);

    it('adds no command when one of them is refused', function (): void {
        $dashboard = Dashboard::make('a');
        expect(fn () => $dashboard->button(Command::link('r', 'R', '/r')->icon('i-lucide-zap'), Command::globalAction('run', 'Run')->icon('i-lucide-zap')))->toThrow(InvalidArgumentException::class);
        expect(isset(dbPage($dashboard)->buttons))->toBeFalse();
    });
});
