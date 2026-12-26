<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Access\HeldPermissions;
use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\Badge;
use Xite\Xitekit\Core\Breadcrumb;
use Xite\Xitekit\Core\Chart\ChartData;
use Xite\Xitekit\Core\Chart\ChartHeight;
use Xite\Xitekit\Core\Chart\ChartKind;
use Xite\Xitekit\Core\Chart\ValueFormat;
use Xite\Xitekit\Core\Chart\WaterfallStep;
use Xite\Xitekit\Core\Confirm;
use Xite\Xitekit\Core\Dashboard\StatContent;
use Xite\Xitekit\Core\Dashboard\Widget;
use Xite\Xitekit\Core\Detail\ActivityBlock;
use Xite\Xitekit\Core\Detail\ActivityEntry;
use Xite\Xitekit\Core\Detail\ActivityPage;
use Xite\Xitekit\Core\Detail\ComponentBlock;
use Xite\Xitekit\Core\Detail\Detail;
use Xite\Xitekit\Core\Detail\DetailItem;
use Xite\Xitekit\Core\Detail\DetailSection;
use Xite\Xitekit\Core\Detail\FieldsBlock;
use Xite\Xitekit\Core\Detail\FlowBlock;
use Xite\Xitekit\Core\Detail\FlowDirection;
use Xite\Xitekit\Core\Detail\FlowEdge;
use Xite\Xitekit\Core\Detail\FlowNode;
use Xite\Xitekit\Core\Detail\FlowState;
use Xite\Xitekit\Core\Detail\MediaBlock;
use Xite\Xitekit\Core\FormRef;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Media;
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

/** A page as the client reads it, checked against the schema. */
function dtPage(Detail $detail): mixed
{
    $value = CanonicalJson::decode(CanonicalJson::encode($detail->toArray()));
    expect(Spec::errors('detail', null, $value))->toBe([]);

    return $value;
}

/** The page head every item fixture shares. */
function dtItemPage(): Detail
{
    return Detail::make('admin.items.show', 'Alpha Widget', '/_xk/items/12', 12)
        ->updatedAt('2026-12-01T09:00:00Z')
        ->back('/items')
        ->breadcrumbs(Breadcrumb::of('Items', '/items'), Breadcrumb::of('Alpha Widget'))
        ->grid(12)
        ->button(
            Command::link('edit', 'Edit', '/items/12/edit')->icon('i-heroicons-pencil'),
            Command::globalAction('archive', 'Archive')->iconFromPayload(null)->color('danger')->confirm(Confirm::dialog('Archive this item?', danger: true)),
        );
}

function dtPhone(): DetailItem
{
    return DetailItem::make('phone', 'Phone', Cell::masked('•••• •• 4567'));
}

/** @return list<DetailSection> */
function dtSections(): array
{
    return [
        DetailSection::make('main')->title('Item')->columns(2)->item(
            DetailItem::make('name', 'Name', Cell::of('Alpha Widget')),
            DetailItem::make('status', 'Status', Cell::of('draft')->text('Draft')->color('gray')),
            DetailItem::make('cost', 'Cost', Cell::money(Money::of('19.90', 'USD'), '$19.90')),
            DetailItem::make('created_at', 'Created', Cell::of('2026-11-20T10:15:00Z')->format(TextFormat::Datetime)),
            DetailItem::make('notes', 'Notes', Cell::null())->span(2),
        ),
        DetailSection::make('contact')->title('Contact')->item(dtPhone(), DetailItem::make('team', 'Team', Cell::of('Blue')->id(3)->href('/teams/3'))),
    ];
}

/** @return list<Widget> */
function dtWidgets(): array
{
    return [
        Widget::stat('orders-total', 'Orders', 7)->span(4),
        Widget::statContent('last-order', 'Last order', StatContent::date('2026-12-01'))->span(4),
        Widget::lazyStat('revenue', 'Revenue', '/_xk/items/12/widgets/revenue')->span(4),
        Widget::lazyTable('orders', '/_xk/items/12/widgets/orders')->title('Orders')->span(12),
    ];
}

function dtMain(): FieldsBlock
{
    return FieldsBlock::make('main')->title('Item')->span(8)->columns(2)->item(DetailItem::make('name', 'Name', Cell::of('Alpha Widget')), dtPhone());
}

function dtRevenue(): Widget
{
    return Widget::chart('revenue', 'Revenue', ChartKind::Bar, ChartData::categories(['Q1', 'Q2', 'Q3'])->values('revenue', 'Revenue', ['1250.5', 1430, '980.25']))
        ->valueFormat(ValueFormat::money('EUR')->decimals(2))->span(6);
}

function dtPhotos(): MediaBlock
{
    return MediaBlock::make('photos')->title('Photos')->span(6)->item(
        Media::of(5, '/media/5/photo.jpg', '/media/5/photo-thumb.jpg', 'photo.jpg', 'image/jpeg', 48213),
        Media::of(6, '/media/6/manual.pdf', null, 'manual.pdf', 'application/pdf', 1048576),
    );
}

function dtHistory(): ActivityBlock
{
    return ActivityBlock::make('history')->title('History')->span(6)->href('/items/12/history')->entry(
        ActivityEntry::make('2026-12-01T09:00:00Z', 'Changed status to Active')->actor('Dana')->icon('i-heroicons-pencil')->color('primary'),
        ActivityEntry::make(new DateTimeImmutable('2026-11-20T12:15:00+02:00'), 'Created'),
    );
}

function dtSparkline(): ComponentBlock
{
    return ComponentBlock::make('price-history', 'PriceSparkline')->title('Price history')->props(['points' => ['19.90', '21.00', '20.50']]);
}

function dtBlocksPage(): Detail
{
    return dtItemPage()->status(Badge::of('Active', 'success'))
        ->meta(DetailItem::make('sku', 'SKU', Cell::of('AW-0012')), DetailItem::make('owner', 'Owner', Cell::of('Blue team')));
}

function dtFlow(): FlowBlock
{
    return FlowBlock::make('decision', 'Decision path')->direction(FlowDirection::Right)
        ->lane('inputs', 'Inputs')->lane('rules', 'Rules')->lane('result', 'Result')
        ->node(
            FlowNode::make('market', 'Market price')->lane('inputs')->icon('i-lucide-store')->badge(Badge::of('Fresh', 'success'))
                ->value('Median', '100.00')->value('Offers', '12')
                ->drawerTitle('Offers used')->drawerRow('Seller A', '98.00')->drawerRow('Seller B', '102.00'),
            FlowNode::make('rule-brand', 'Brand coefficient')->lane('rules')->state(FlowState::Changed)->value('Factor', '× 1.125'),
            FlowNode::make('rule-floor', 'Floor')->lane('rules')->state(FlowState::Added)->href('/rules/7'),
            FlowNode::make('price', 'Recommended price')->lane('result')->value('Price', '104.00'),
        )
        ->edge(FlowEdge::make('market', 'rule-brand')->label('median'), FlowEdge::make('rule-brand', 'rule-floor'), FlowEdge::make('rule-floor', 'price')->state(FlowState::Added));
}

function dtTable(): Table
{
    return Table::make('item.orders')->endpoint('/_xk/table/item.orders')->column(Column::text('number')->title('Number'), Column::text('cost')->title('Cost')->can('orders.cost'));
}

function dtRows(): TableData
{
    return TableData::of([Row::of(1)->cell('number', Cell::of('ORD-1'))->cell('cost', Cell::of('9'))], TableMeta::paginate(1, 25, 1));
}

describe('detail pages', function (): void {
    it('rebuilds the page fixtures', function (string $file, Closure $build): void {
        expect(dtPage($build()))->toEqual(Spec::json("fixtures/detail/valid/{$file}.json"));
    })->with([
        'minimal' => ['minimal', fn () => Detail::make('admin.items.show', 'Alpha Widget', '/_xk/items/12', 12)],
        'string key' => ['string-key', fn () => Detail::make('admin.items.show', 'Beta Gadget', '/_xk/items/item-7f3a', 'item-7f3a')
            ->section(DetailSection::make('main')->item(DetailItem::make('name', 'Name', Cell::of('Beta Gadget'))))],
        'keyless modal' => ['modal-create-keyless', fn () => Detail::make('admin.organizations.show', 'Acme Ltd', '/_xk/organizations/7', 7)
            ->button(Command::globalModal('invite', 'Invite member', FormRef::to('admin.invitations.form')->endpoint('/_xk/form/admin.invitations.form/7')->keyless())->icon('i-heroicons-user-plus'))],
        'item' => ['item', fn () => dtItemPage()->section(...dtSections())->widget(...dtWidgets())],
        'live stat' => ['widgets-live-stat', fn () => dtItemPage()->section(...dtSections())->widget(
            ...array_slice(dtWidgets(), 0, 3),
            ...[Widget::lazyStat('open-tickets', 'Open tickets', '/_xk/detail/orders/42/widgets/open-tickets')->refreshMs(60000), dtWidgets()[3]],
        )],
        'sections, status and meta' => ['sections-status-meta', fn () => dtItemPage()->status(Badge::of('Draft'))
            ->meta(DetailItem::make('sku', 'SKU', Cell::of('AW-0012')))->section(...dtSections())->widget(...dtWidgets())],
        'blocks' => ['blocks', fn () => dtBlocksPage()->block(
            dtMain(),
            Widget::stat('orders-total', 'Orders', 7)->span(4),
            Widget::lazyStat('open-tickets', 'Open tickets', '/_xk/detail/orders/42/widgets/open-tickets')->refreshMs(60000),
            dtRevenue(),
            Widget::lazyTable('orders', '/_xk/items/12/widgets/orders')->title('Orders')->span(12),
            dtPhotos(), dtHistory(), dtSparkline(),
        )],
        'blocks with older activity' => ['blocks-activity-more', fn () => dtBlocksPage()->block(
            dtMain(), Widget::stat('orders-total', 'Orders', 7)->span(4), dtRevenue(),
            Widget::lazyTable('orders', '/_xk/items/12/widgets/orders')->title('Orders')->span(12),
            dtPhotos(), dtHistory()->older('/_xk/detail/admin.items.show/12/activity/history', 'v1.k3Jq9xT0bQ2mZcW8pL4sYw'), dtSparkline(),
        )],
        'table reorder' => ['blocks-table-reorder', fn () => dtBlocksPage()->block(
            dtMain(), Widget::stat('orders-total', 'Orders', 7)->span(4), dtRevenue(),
            Widget::lazyTable('orders', '/_xk/items/12/widgets/orders')->title('Orders')->span(12)->features(new TableFeatures(reorder: true)),
            dtPhotos(), dtHistory(), dtSparkline(),
        )],
        'empty blocks' => ['blocks-empty', fn () => dtItemPage()->block()],
        'flow' => ['blocks-flow', fn () => Detail::make('admin.items.show', 'Alpha Widget', '/_xk/items/12', 12)->block(
            dtFlow(),
            Widget::chart('steps', 'Price steps', ChartKind::Waterfall, ChartData::waterfall('price', 'Price', [
                WaterfallStep::change('Base', 100), WaterfallStep::change('Brand', '12.5'), WaterfallStep::change('Condition', '-8.25'),
                WaterfallStep::total('Subtotal'), WaterfallStep::change('Rounding', '-0.25'), WaterfallStep::total('Result'),
            ]))
                ->valueFormat(ValueFormat::number()->decimals(2))->yLabel('Price'),
        )],
    ]);

    it('never mixes blocks with sections or widgets (D77)', function (): void {
        expect(fn () => Detail::make('a', 'A', '/_xk/a', 1)->section(DetailSection::make('s'))->block(dtMain()))->toThrow(InvalidArgumentException::class, 'D77')
            ->and(fn () => Detail::make('a', 'A', '/_xk/a', 1)->widget(Widget::stat('s', 'S', 1))->block(dtMain()))->toThrow(InvalidArgumentException::class, 'D77')
            ->and(fn () => Detail::make('a', 'A', '/_xk/a', 1)->block()->section(DetailSection::make('s')))->toThrow(InvalidArgumentException::class, 'D77')
            ->and(fn () => Detail::make('a', 'A', '/_xk/a', 1)->block()->widget(Widget::stat('s', 'S', 1)))->toThrow(InvalidArgumentException::class, 'D77');
    });

    it('refuses what the schema refuses at build time', function (Closure $build, string $message): void {
        expect($build)->toThrow(InvalidArgumentException::class, $message);
    })->with([
        'empty title' => [fn () => Detail::make('a', '', '/_xk/a', 1), 'title'],
        'root endpoint' => [fn () => Detail::make('a', 'A', '/', 1), 'endpoint'],
        'trailing slash' => [fn () => Detail::make('a', 'A', '/_xk/a/', 1), 'endpoint'],
        'unsafe key' => [fn () => Detail::make('a', 'A', '/_xk/a', 9007199254740992), 'safe'],
        'offset updatedAt' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->updatedAt('2026-12-01T09:00:00+02:00'), 'UTC instant'],
        'javascript back' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->back('javascript:alert(1)'), 'same-origin'],
        'row command' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->button(Command::rowAction('x', 'X')->icon('i-lucide-zap')), 'global'],
        'bulk command' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->button(Command::bulk('x', 'X')->icon('i-lucide-zap')), 'global'],
        'meta span' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->meta(DetailItem::make('a', 'A', Cell::of(1))->span(1)), 'span'],
        'javascript item href' => [fn () => Cell::of('a')->href('javascript:alert(1)'), 'href'],
        'empty item label' => [fn () => DetailItem::make('a', '', Cell::of(1)), 'label'],
        'item name' => [fn () => DetailItem::make('a-b', 'A', Cell::of(1)), 'name'],
        'item span' => [fn () => DetailItem::make('a', 'A', Cell::of(1))->span(5), 'span'],
        'section columns' => [fn () => DetailSection::make('a')->columns(0), 'columns'],
        'block span' => [fn () => dtMain()->span(13), 'span'],
        'grid' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->grid(13), 'grid'],
        'component name' => [fn () => ComponentBlock::make('a', 'priceSparkline'), 'component name'],
        'component props list' => [fn () => ComponentBlock::make('a', 'Price')->props([1, 2]), 'object'],
        'media over 100' => [fn () => MediaBlock::make('a')->item(...array_map(fn (int $id): Media => Media::of($id, "/m/{$id}"), range(1, 101))), '100'],
        'media javascript url' => [fn () => Media::of(1, 'javascript:alert(1)'), 'media'],
        'activity offset time' => [fn () => ActivityEntry::make('2026-12-01T09:00:00+02:00', 'A'), 'UTC instant'],
        'activity empty text' => [fn () => ActivityEntry::make('2026-12-01T09:00:00Z', ''), 'text'],
        'activity absolute href' => [fn () => ActivityBlock::make('a')->href('https://example.test/a'), 'same-origin'],
        'activity url outside xk' => [fn () => ActivityBlock::make('a')->older('/items/12/history', 'c1'), '/_xk/'],
        'activity url query' => [fn () => ActivityBlock::make('a')->older('/_xk/a?b=1', 'c1'), '/_xk/'],
        'activity cursor too long' => [fn () => ActivityBlock::make('a')->older('/_xk/a', str_repeat('a', 513)), 'cursor'],
        'activity cursor control' => [fn () => ActivityPage::of([], "a\nb"), 'cursor'],
        'flow css badge' => [fn () => Badge::of('A', '#ff0000'), 'color'],
        'flow node href and drawer' => [fn () => FlowNode::make('a', 'A')->drawerRow('a', 'b')->href('/a'), 'drawer'],
        'flow node drawer and href' => [fn () => FlowNode::make('a', 'A')->href('/a')->drawerRow('a', 'b'), 'link'],
        'flow node absolute href' => [fn () => FlowNode::make('a', 'A')->href('https://example.test/a'), 'same-origin'],
        'flow node 5 badges' => [fn () => FlowNode::make('a', 'A')->badge(...[Badge::of('a')])->badge(Badge::of('b'))->badge(Badge::of('c'))->badge(Badge::of('d'))->badge(Badge::of('e')), 'badges'],
        'flow node 9 values' => [fn () => array_reduce(range(1, 9), fn (FlowNode $node, int $i): FlowNode => $node->value("v{$i}", 'x'), FlowNode::make('a', 'A')), 'values'],
        'flow node long title' => [fn () => FlowNode::make('a', str_repeat('a', 121)), 'title'],
        'flow value long text' => [fn () => FlowNode::make('a', 'A')->value('a', str_repeat('a', 501)), 'text'],
        'flow drawer 51 rows' => [fn () => array_reduce(range(1, 51), fn (FlowNode $node, int $i): FlowNode => $node->drawerRow("r{$i}", 'x'), FlowNode::make('a', 'A')), 'rows'],
        'flow self edge' => [fn () => FlowEdge::make('a', 'a'), 'itself'],
        'flow duplicate edge' => [fn () => FlowBlock::make('f', 'F')->edge(FlowEdge::make('a', 'b'), FlowEdge::make('a', 'b')), 'more than one edge'],
        'flow duplicate lane' => [fn () => FlowBlock::make('f', 'F')->lane('a', 'A')->lane('a', 'B'), 'lane id'],
        'flow duplicate node' => [fn () => FlowBlock::make('f', 'F')->node(FlowNode::make('a', 'A'), FlowNode::make('a', 'B')), 'node id'],
        'flow without title' => [fn () => FlowBlock::make('f', ''), 'title'],
        'out-of-range date' => [fn () => ActivityEntry::make((new DateTimeImmutable('2026-01-01T00:00:00Z'))->setDate(12026, 1, 1), 'A'), 'UTC instant'],
        'component props float' => [fn () => ComponentBlock::make('c', 'Widget')->props(['ratio' => 1.5]), 'safe'],
        'component props not JSON' => [fn () => ComponentBlock::make('c', 'Widget')->props(['bad' => "\xff"]), 'plain JSON'],
        'flow long lane title' => [fn () => FlowBlock::make('f', 'F')->lane('a', str_repeat('a', 81)), 'lane title'],
    ]);

    it('refuses what the schema refuses when serialized', function (Closure $build, string $message): void {
        expect(fn () => $build()->toArray())->toThrow(InvalidPayload::class, $message);
    })->with([
        'masked cell with href' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->section(DetailSection::make('s')->item(DetailItem::make('a', 'A', Cell::masked('••')->href('/a')))), 'masked'],
        'empty cell' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->section(DetailSection::make('s')->item(DetailItem::make('a', 'A', Cell::empty()))), 'empty cell'],
        'seven meta items' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->meta(...array_map(fn (int $i): DetailItem => DetailItem::make("m{$i}", 'M', Cell::of($i)), range(1, 7))), 'meta'],
        'duplicate item name' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->meta(DetailItem::make('a', 'A', Cell::of(1)))->section(DetailSection::make('s')->item(DetailItem::make('a', 'A', Cell::of(1)))), 'not unique'],
        'duplicate section id' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->section(DetailSection::make('s')->item(DetailItem::make('a', 'A', Cell::of(1))), DetailSection::make('s')->item(DetailItem::make('b', 'B', Cell::of(1)))), 'not unique'],
        'item span over columns' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->section(DetailSection::make('s')->columns(1)->item(DetailItem::make('a', 'A', Cell::of(1))->span(2))), 'columns'],
        'fields block item span' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->block(FieldsBlock::make('s')->columns(1)->item(DetailItem::make('a', 'A', Cell::of(1))->span(2))), 'columns'],
        'duplicate fields item name' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->meta(DetailItem::make('a', 'A', Cell::of(1)))->block(FieldsBlock::make('s')->item(DetailItem::make('a', 'A', Cell::of(1)))), 'not unique'],
        'duplicate button key' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->button(Command::link('e', 'E', '/e')->icon('i-lucide-zap'), Command::globalAction('e', 'E')->icon('i-lucide-zap')), 'D39'],
        'duplicate block id' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->block(dtMain(), dtPhotos(), MediaBlock::make('main')->item(Media::of(1, '/m/1'))), 'not unique'],
        'block id of a stat' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->block(dtPhotos(), Widget::stat('photos', 'P', 1)), 'not unique'],
        'block span over grid' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->grid(6)->block(dtMain()), 'span'],
        'widget span over grid' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->grid(3)->widget(Widget::stat('a', 'A', 1)->span(4)), 'span'],
        'duplicate widget id' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->widget(Widget::stat('a', 'A', 1), Widget::stat('a', 'B', 2)), 'not unique'],
        'duplicate media id' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->block(MediaBlock::make('m')->item(Media::of(1, '/m/1'), Media::of(1, '/m/2'))), 'media id'],
        'masked cell with text' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->section(DetailSection::make('s')->item(DetailItem::make('a', 'A', Cell::masked('••')->text('x')))), 'masked'],
        'money cell without formatted' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->section(DetailSection::make('s')->item(DetailItem::make('a', 'A', Cell::of(Money::of(1, 'USD'))))), 'formatted'],
        'flow unknown lane' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->block(FlowBlock::make('f', 'F')->lane('a', 'A')->node(FlowNode::make('n', 'N')->lane('b'))), 'no lane `b`'],
        'flow node without lane' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->block(FlowBlock::make('f', 'F')->lane('a', 'A')->node(FlowNode::make('n', 'N'))), 'has no lane'],
        'flow edge unknown node' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->block(FlowBlock::make('f', 'F')->node(FlowNode::make('a', 'A'))->edge(FlowEdge::make('a', 'b'))), 'names no node'],
        'flow drawer title only' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->block(FlowBlock::make('f', 'F')->node(FlowNode::make('a', 'A')->drawerTitle('T'))), 'drawer'],
        'flow 1050 drawer rows' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->block(FlowBlock::make('f', 'F')->node(...array_map(
            fn (int $n): FlowNode => array_reduce(range(1, 50), fn (FlowNode $node, int $i): FlowNode => $node->drawerRow("r{$i}", 'x'), FlowNode::make("n{$n}", 'N')),
            range(1, 21),
        ))), 'drawer rows'],
        'activity over 100 with a cursor' => [fn () => Detail::make('a', 'A', '/_xk/a', 1)->block(ActivityBlock::make('h')->older('/_xk/h', 'c1')->entry(...array_map(fn (int $i): ActivityEntry => ActivityEntry::make('2026-12-01T09:00:00Z', "e{$i}"), range(1, 101)))), 'at most 100'],
    ]);

    it('leaves out what the actor may not see', function (): void {
        $detail = Detail::make('a', 'A', '/_xk/a', 1)
            ->status(Badge::of('Hot'))->statusCan('items.status')
            ->meta(DetailItem::make('sku', 'SKU', Cell::of('A-1')), DetailItem::make('cost', 'Cost', Cell::of('9'))->can('items.cost'))
            ->section(
                DetailSection::make('main')->item(DetailItem::make('name', 'Name', Cell::of('A')), DetailItem::make('margin', 'Margin', Cell::of('3'))->can('items.cost')),
                DetailSection::make('secret')->item(DetailItem::make('supplier', 'Supplier', Cell::of('S'))->can('items.cost')),
                DetailSection::make('gone')->item(DetailItem::make('debug', 'Debug', Cell::of('d'))->visibleIf(false)),
            )
            ->widget(Widget::stat('orders', 'Orders', 1), Widget::stat('revenue', 'Revenue', 2)->can('items.cost'))
            ->button(Command::globalAction('archive', 'Archive')->icon('i-lucide-zap')->can('items.archive'));
        expect(fn () => $detail->toArray())->toThrow(UnresolvedPermission::class);
        $guest = dtPage($detail->authorize([]));
        expect(isset($guest->status))->toBeFalse()
            ->and(array_map(fn (object $item): string => $item->name, $guest->meta))->toBe(['sku'])
            ->and(array_map(fn (object $section): string => $section->id, $guest->sections))->toBe(['main'])
            ->and($guest->sections[0]->items)->toHaveCount(1)
            ->and($guest->widgets)->toHaveCount(1)
            ->and($guest->buttons)->toBe([])
            ->and($detail->buttonCall('archive'))->toBeNull();
        $full = dtPage($detail->authorize(['items.status', 'items.cost', 'items.archive']));
        expect($full->status)->toEqual((object) ['text' => 'Hot'])
            ->and($full->meta)->toHaveCount(2)
            ->and(array_map(fn (object $section): string => $section->id, $full->sections))->toBe(['main', 'secret'])
            ->and($full->widgets)->toHaveCount(2)
            ->and($detail->buttonCall('archive')?->key)->toBe('archive')
            ->and($detail->buttonCall('nope'))->toBeNull();
    });

    it('leaves out blocks with nothing to show', function (): void {
        $detail = Detail::make('a', 'A', '/_xk/a', 1)->block(
            FieldsBlock::make('main')->item(DetailItem::make('cost', 'Cost', Cell::of('9'))->can('items.cost')),
            MediaBlock::make('photos'),
            ActivityBlock::make('history')->entry(ActivityEntry::make('2026-12-01T09:00:00Z', 'Cost set')->can('items.cost'), ActivityEntry::make('2026-12-01T08:00:00Z', 'Debug')->visibleIf(false)),
            Widget::chart('empty', 'Empty', ChartKind::Bar, ChartData::categories([])),
            dtSparkline()->can('items.cost'),
            FlowBlock::make('flow', 'Flow')->lane('in', 'In')->lane('out', 'Out')
                ->node(FlowNode::make('a', 'A')->lane('in'), FlowNode::make('b', 'B')->lane('out')->can('items.cost'))->edge(FlowEdge::make('a', 'b')),
        );
        $guest = dtPage($detail->authorize([]));
        expect(array_map(fn (object $block): string => $block->id, $guest->blocks))->toBe(['flow'])
            ->and($guest->blocks[0]->lanes)->toEqual([(object) ['id' => 'in', 'title' => 'In']])
            ->and(isset($guest->blocks[0]->edges))->toBeFalse();
        $full = dtPage($detail->authorize(['items.cost']));
        expect(array_map(fn (object $block): string => $block->id, $full->blocks))->toBe(['main', 'history', 'price-history', 'flow'])
            ->and($full->blocks[1]->items)->toHaveCount(1)
            ->and($full->blocks[3]->lanes)->toHaveCount(2)
            ->and($full->blocks[3]->edges)->toHaveCount(1);
    });

    it('drops a flow block whose nodes are all hidden and still checks its edges', function (): void {
        $hidden = FlowBlock::make('f', 'F')->node(FlowNode::make('a', 'A')->visibleIf(false));
        expect(dtPage(Detail::make('a', 'A', '/_xk/a', 1)->block($hidden))->blocks)->toBe([])
            ->and(fn () => Detail::make('a', 'A', '/_xk/a', 1)->block((clone $hidden)->edge(FlowEdge::make('a', 'z')))->toArray())
            ->toThrow(InvalidPayload::class, 'names no node');
    });

    it('sends at most 100 activity entries without a cursor', function (): void {
        $block = ActivityBlock::make('h')->entry(...array_map(fn (int $i): ActivityEntry => ActivityEntry::make('2026-12-01T09:00:00Z', "e{$i}"), range(1, 120)));
        $page = dtPage(Detail::make('a', 'A', '/_xk/a', 1)->block($block));
        expect($page->blocks[0]->items)->toHaveCount(100)->and($page->blocks[0]->items[99]->text)->toBe('e100');
    });

    it('refuses secret-looking items unless masked, null or cleared', function (): void {
        $page = fn (DetailItem $item): Detail => Detail::make('a', 'A', '/_xk/a', 1)->section(DetailSection::make('s')->item($item));
        expect(fn () => $page(DetailItem::make('api_key', 'API key', Cell::of('sk-1')))->toArray())->toThrow(InvalidPayload::class, 'looks like a secret')
            ->and(fn () => Detail::make('a', 'A', '/_xk/a', 1)->meta(DetailItem::make('password', 'Password', Cell::of('x')))->toArray())->toThrow(InvalidPayload::class, 'looks like a secret')
            ->and(fn () => Detail::make('a', 'A', '/_xk/a', 1)->block(FieldsBlock::make('f')->item(DetailItem::make('access_token', 'Token', Cell::of('x'))))->toArray())->toThrow(InvalidPayload::class, 'looks like a secret')
            ->and(dtPage($page(DetailItem::make('api_key', 'API key', Cell::masked('sk-••••'))))->sections[0]->items[0]->value->masked)->toBeTrue()
            ->and(dtPage($page(DetailItem::make('api_key', 'API key', Cell::null())))->sections[0]->items)->toHaveCount(1)
            ->and(dtPage($page(DetailItem::make('sort_key', 'Sort key', Cell::of('a'))))->sections[0]->items)->toHaveCount(1)
            ->and(dtPage($page(DetailItem::make('token_count', 'Tokens', Cell::of(3))->notSecret()))->sections[0]->items)->toHaveCount(1)
            ->and(dtPage($page(DetailItem::make('api_key', 'API key', Cell::of('sk-1'))->visibleIf(false)))->sections)->toBe([]);
    });

    it('refuses component props that look like secrets at any depth', function (array $props, string $path): void {
        $page = Detail::make('a', 'A', '/_xk/a', 1)->block(ComponentBlock::make('c', 'Widget')->props($props));
        expect(fn () => $page->toArray())->toThrow(InvalidPayload::class, "`{$path}`");
    })->with([
        'top' => [['apiKey' => 'x'], 'apiKey'],
        'nested' => [['config' => ['client_secret' => 'x']], 'config.client_secret'],
        'in a list' => [['rows' => [['ok' => 1], ['sessionHandle' => 'h']]], 'rows.sessionHandle'],
        'cookie' => [['authCookie' => 'c'], 'authCookie'],
        'signature' => [['url' => ['signature' => 's']], 'url.signature'],
    ]);

    it('sends component props cleared with notSecret', function (): void {
        $block = ComponentBlock::make('c', 'Widget')->props(['config' => ['token_count' => 3], 'points' => []])->notSecret('config.token_count');
        expect(dtPage(Detail::make('a', 'A', '/_xk/a', 1)->block($block))->blocks[0]->props)
            ->toEqual((object) ['config' => (object) ['token_count' => 3], 'points' => []]);
    });

    it('copies parts on intake so pages never share gates', function (): void {
        $item = DetailItem::make('salary', 'Salary', Cell::masked('••'))->can('pay');
        $entry = ActivityEntry::make('2026-12-01T09:00:00Z', 'Paid')->can('pay');
        $a = Detail::make('a', 'A', '/_xk/a', 1)->section(DetailSection::make('s')->item($item));
        $b = Detail::make('b', 'B', '/_xk/b', 2)->section(DetailSection::make('s')->item($item));
        $block = ActivityBlock::make('h')->entry($entry);
        $a->authorize(['pay']);
        $block->authorize(HeldPermissions::of(['pay']));
        expect(fn () => $b->toArray())->toThrow(UnresolvedPermission::class)
            ->and($b->revealableItem('salary'))->toBeNull()
            ->and(fn () => ActivityPage::of([$entry], null)->toArray())->toThrow(UnresolvedPermission::class);
    });

    it('snapshots component props when set', function (): void {
        $live = new class implements JsonSerializable
        {
            public array $data = ['label' => 'ok'];

            public function jsonSerialize(): array
            {
                return $this->data;
            }
        };
        $block = ComponentBlock::make('c', 'Widget')->props(['live' => $live]);
        $live->data = ['password' => 'x', 'ratio' => 1.5];
        expect(dtPage(Detail::make('a', 'A', '/_xk/a', 1)->block($block))->blocks[0]->props)->toEqual((object) ['live' => (object) ['label' => 'ok']])
            ->and(fn () => Detail::make('a', 'A', '/_xk/a', 1)->block(ComponentBlock::make('c', 'Widget')->props(['live' => $live]))->toArray())
            ->toThrow(InvalidArgumentException::class);
    });

    it('caps the sent blocks, not the declared ones', function (): void {
        $blocks = array_map(fn (int $i): Widget => Widget::stat("s{$i}", 'S', $i)->visibleIf($i <= 100), range(1, 120));
        expect(dtPage(Detail::make('a', 'A', '/_xk/a', 1)->block(...$blocks))->blocks)->toHaveCount(100)
            ->and(fn () => Detail::make('a', 'A', '/_xk/a', 1)->block(...array_map(fn (int $i): Widget => Widget::stat("s{$i}", 'S', $i), range(1, 101)))->toArray())
            ->toThrow(InvalidPayload::class, 'at most 100');
    });

    it('checks hidden flow nodes too and drops an activity block whose entries are all hidden', function (): void {
        expect(fn () => Detail::make('a', 'A', '/_xk/a', 1)->block(FlowBlock::make('f', 'F')->node(FlowNode::make('a', 'A'), FlowNode::make('b', 'B')->drawerTitle('T')->visibleIf(false)))->toArray())
            ->toThrow(InvalidPayload::class, 'drawer')
            ->and(dtPage(Detail::make('a', 'A', '/_xk/a', 1)->block(ActivityBlock::make('h')->older('/_xk/h', 'c1')->entry(ActivityEntry::make('2026-12-01T09:00:00Z', 'A')->visibleIf(false))))->blocks)->toBe([]);
    });

    it('hides the columns of embedded table widget blocks', function (): void {
        $detail = Detail::make('a', 'A', '/_xk/a', 1)->block(Widget::table('orders', dtTable(), dtRows())->title('Orders'));
        expect(fn () => $detail->toArray())->toThrow(UnresolvedPermission::class);
        $columns = fn (object $page): array => array_map(fn (object $column): string => $column->name, $page->blocks[0]->table->columns);
        expect($columns(dtPage($detail->authorize([]))))->toBe(['number'])
            ->and($columns(dtPage($detail->authorize(['orders.cost']))))->toBe(['number', 'cost'])
            ->and($columns(dtPage($detail->authorize([]))))->toBe(['number']);
    });

    it('finds the masked item a reveal names', function (): void {
        $detail = Detail::make('a', 'A', '/_xk/a', 1)
            ->meta(DetailItem::make('vat', 'VAT', Cell::masked('••12')))
            ->block(
                FieldsBlock::make('main')->item(dtPhone(), DetailItem::make('name', 'Name', Cell::of('A'))),
                FieldsBlock::make('cost')->can('items.cost')->item(DetailItem::make('margin', 'Margin', Cell::masked('••'))),
                FieldsBlock::make('hidden')->item(DetailItem::make('iban', 'IBAN', Cell::masked('••'))->can('items.bank')),
            )->authorize([]);
        expect($detail->revealableItem('phone')?->name)->toBe('phone')
            ->and($detail->revealableItem('vat')?->name)->toBe('vat')
            ->and($detail->revealableItem('name'))->toBeNull()
            ->and($detail->revealableItem('margin'))->toBeNull()
            ->and($detail->revealableItem('iban'))->toBeNull()
            ->and($detail->authorize(['items.cost', 'items.bank'])->revealableItem('margin')?->name)->toBe('margin')
            ->and($detail->revealableItem('iban')?->name)->toBe('iban');
    });

    it('authorizes the tables of table widget blocks', function (): void {
        $detail = Detail::make('a', 'A', '/_xk/a', 1)->block(Widget::stat('a', 'A', 1)->can('x'));
        expect(dtPage($detail->authorize([]))->blocks)->toBe([])
            ->and(dtPage($detail->authorize(['x']))->blocks)->toHaveCount(1);
    });

    it('keeps clones apart', function (): void {
        $detail = Detail::make('a', 'A', '/_xk/a', 1)->status(Badge::of('S'))->statusCan('s')->block(dtMain()->can('m'));
        $copy = clone $detail;
        $detail->authorize(['s', 'm']);
        expect(fn () => $copy->toArray())->toThrow(UnresolvedPermission::class)
            ->and(dtPage($copy->authorize([])))->not->toHaveProperty('status')
            ->and(dtPage($detail)->blocks)->toHaveCount(1);
    });

    it('converts entry times to UTC', function (): void {
        expect(ActivityEntry::make(new DateTimeImmutable('2026-12-01T11:00:00+02:00'), 'A')->at)->toBe('2026-12-01T09:00:00Z');
    });

    it('uses chart heights on flow blocks', function (): void {
        $flow = FlowBlock::make('f', 'F')->height(ChartHeight::Lg)->direction(FlowDirection::Down)->node(FlowNode::make('a', 'A'));
        expect(dtPage(Detail::make('a', 'A', '/_xk/a', 1)->block($flow))->blocks[0])->toEqual((object) ['type' => 'flow', 'id' => 'f', 'title' => 'F', 'direction' => 'down', 'height' => 'lg', 'nodes' => [(object) ['id' => 'a', 'title' => 'A']]]);
    });
});

describe('activity pages', function (): void {
    it('rebuilds the activity page fixtures', function (): void {
        $answer = fn (ActivityPage $page): mixed => CanonicalJson::decode(CanonicalJson::encode($page->toArray()));
        expect($answer(ActivityPage::end()))->toEqual(Spec::json('fixtures/detail/defs/activityPage/valid/end.json'))
            ->and(Spec::errors('detail', 'activityPage', $answer(ActivityPage::end())))->toBe([]);
        $more = Spec::json('fixtures/detail/defs/activityPage/valid/more.json');
        $entries = array_map(function (object $entry): ActivityEntry {
            $built = ActivityEntry::make($entry->at, $entry->text);
            foreach (['actor', 'icon', 'color'] as $key) {
                if (isset($entry->{$key})) {
                    $built->{$key}($entry->{$key});
                }
            }

            return $built;
        }, $more->items);
        expect($answer(ActivityPage::of($entries, $more->cursor)))->toEqual($more);
    });

    it('gates entries and caps a page at 100', function (): void {
        $page = ActivityPage::of([ActivityEntry::make('2026-12-01T09:00:00Z', 'A'), ActivityEntry::make('2026-12-01T08:00:00Z', 'B')->can('x')], 'c2');
        expect(fn () => $page->toArray())->toThrow(UnresolvedPermission::class)
            ->and($page->authorize([])->toArray()['items'])->toHaveCount(1)
            ->and($page->authorize(['x'])->toArray()['items'])->toHaveCount(2)
            ->and(fn () => ActivityPage::of(array_map(fn (int $i): ActivityEntry => ActivityEntry::make('2026-12-01T09:00:00Z', "e{$i}"), range(1, 101)), null)->toArray())
            ->toThrow(InvalidPayload::class, 'at most 100');
    });

    it('reads the cursor of a request', function (string $query, ?string $cursor): void {
        expect(ActivityPage::cursorOf($query))->toBe($cursor);
    })->with([
        ['cursor=v1.abc', 'v1.abc'],
        ['?a=1&cursor=v1.abc&cursor=v2', 'v1.abc'],
        ['cursor=a%20b', null],
        ['cursor=', null],
        ['other=1', null],
    ]);
});
