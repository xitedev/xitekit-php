<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Confirm;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\Money\Money;
use Xite\Xitekit\Core\Table\Cell;
use Xite\Xitekit\Core\Table\CellItem;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Command;
use Xite\Xitekit\Core\Table\Decoration;
use Xite\Xitekit\Core\Table\Filter;
use Xite\Xitekit\Core\Table\IgnoredParam;
use Xite\Xitekit\Core\Table\IgnoreReason;
use Xite\Xitekit\Core\Table\Included;
use Xite\Xitekit\Core\Table\RelatedRow;
use Xite\Xitekit\Core\Table\ReorderRequest;
use Xite\Xitekit\Core\Table\Row;
use Xite\Xitekit\Core\Table\RowNames;
use Xite\Xitekit\Core\Table\Search;
use Xite\Xitekit\Core\Table\SearchRelation;
use Xite\Xitekit\Core\Table\SearchState;
use Xite\Xitekit\Core\Table\SelectedRows;
use Xite\Xitekit\Core\Table\Selection;
use Xite\Xitekit\Core\Table\SelectionRequest;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableData;
use Xite\Xitekit\Core\Table\TableInclude;
use Xite\Xitekit\Core\Table\TableMeta;
use Xite\Xitekit\Core\Table\TableQuery;
use Xite\Xitekit\Core\Table\TextFormat;
use Xite\Xitekit\Tests\Support\Spec;

/** The answer as the client reads it, checked against the vendored schema. */
function dataWire(TableData $data): mixed
{
    $value = CanonicalJson::decode(CanonicalJson::encode($data->toArray()));
    expect(Spec::errors('table-data', null, $value))->toBe([]);

    return $value;
}

function orders(): Table
{
    return Table::make('orders')
        ->endpoint('/_xk/table/orders')
        ->column(
            Column::text('number')->sortable()->searchable(),
            Column::relation('customer')->filterable('customer_id')->decoration(Decoration::quickFilter('customer_id')),
            Column::text('phone')->masked(Mask::phone(4)),
            Column::text('cost', TextFormat::Money)->sortable('cost_amount')->filterable()->can('orders.cost'),
            Column::stack('who', Column::text('email')->can('orders.email'), Column::text('nick')),
        )
        ->filter(
            Filter::asyncSelect('customer_id', 'customers'),
            Filter::number('cost'),
            Filter::text('flag')->can('orders.flag'),
            Filter::text('status')->default('open'),
        )
        ->search(Search::fields('number')->allowlist('number')->relation(SearchRelation::of('customer', 'name')))
        ->sort('number', 'number', 'cost_amount')
        ->include('lines', TableInclude::of('payments')->can('orders.payments'))
        ->command(
            Command::rowAction('cancel', 'Cancel')->icon('i-lucide-zap')->confirm('Cancel this order?'),
            Command::rowAction('archive', 'Archive')->icon('i-lucide-zap'),
            Command::rowLink('open', 'Open')->icon('i-lucide-zap'),
            Command::rowAction('refund', 'Refund')->icon('i-lucide-zap')->can('orders.refund'),
            Command::rowAction('touch', 'Touch')->icon('i-lucide-zap')->noConfirm(),
        )
        ->authorize([]);
}

function orderRow(): Row
{
    return Row::of(1041)
        ->cell('number', Cell::of('A-1041'))
        ->cell('customer', Cell::relation('Acme', '/customers/7')->quickFilter('customer_id', 7))
        ->cell('phone', Cell::masked('•••• •• 4567'))
        ->cell('cost', Cell::money(Money::of('12.50', 'USD'), '$12.50'))
        ->cell('email', Cell::of('a@example.test'))
        ->cell('nick', Cell::of('al'))
        ->buttons('cancel', 'archive', 'refund')
        ->link('open', '/orders/1041')
        ->link('refund', '/orders/1041/refund');
}

it('sends only what the actor may see', function (): void {
    $data = orders()->visibleData(TableData::of([orderRow()], TableQuery::parse(orders(), '')->meta(1)));
    $row = dataWire($data)->rows[0];
    expect(array_keys(get_object_vars($row->cells)))->toBe(['customer', 'nick', 'number', 'phone'])
        ->and($row->cells->customer->filter->value)->toBe(7)
        ->and($row->buttons)->toBe(['cancel', 'archive'])
        ->and(array_keys(get_object_vars($row->links)))->toBe(['open']);
});

it('refuses a raw value in a masked column (D113)', function (): void {
    $raw = Row::of(1)->cell('phone', Cell::of('+380501234567'));
    expect(fn () => orders()->visibleData(TableData::of([$raw], TableMeta::paginate(1, 25, 1))))->toThrow(InvalidPayload::class, 'masked column `phone`');
    $wrong = Row::of(1)->cell('phone', Cell::masked('*** 4567'));
    expect(fn () => orders()->visibleData(TableData::of([$wrong], TableMeta::paginate(1, 25, 1))))->toThrow(InvalidPayload::class);
    $null = Row::of(1)->cell('phone', Cell::null());
    expect(dataWire(orders()->visibleData(TableData::of([$null], TableMeta::paginate(1, 25, 1))))->rows[0]->cells->phone->v)->toBeNull();
});

it('refuses cells that could rebuild a masked value', function (Cell $cell): void {
    expect(fn () => $cell->toArray())->toThrow(InvalidPayload::class);
})->with([
    'text' => fn () => Cell::masked('••••')->text('+380'),
    'copy' => fn () => Cell::masked('••••')->copy('+380'),
    'href' => fn () => Cell::masked('••••')->href('/x'),
    'tooltip' => fn () => Cell::masked('••••')->tooltip('x'),
    'money without formatted' => fn () => Cell::of(Money::of('1', 'USD')),
    'format money without formatted' => fn () => Cell::of('1')->format(TextFormat::Money),
]);

it('refuses unsafe cell and row values at once', function (Closure $build): void {
    expect($build)->toThrow(InvalidArgumentException::class);
})->with([
    'js href' => [fn () => Cell::of('x')->href('javascript:alert(1)')],
    'unsafe integer' => [fn () => Cell::of(9007199254740992)],
    'row link absolute' => [fn () => Row::of(1)->link('open', 'https://evil.example')],
    'row link protocol relative' => [fn () => Row::of(1)->link('open', '//evil.example')],
    'row key unsafe' => [fn () => Row::of(9007199254740992)],
    'bad button' => [fn () => Row::of(1)->buttons('Bad')],
    'item js href' => [fn () => CellItem::of('x', href: 'javascript:x')],
]);

it('drops quick filters the actor is not sent or that the filter does not take (D90)', function (): void {
    $table = Table::make('t')
        ->column(
            Column::text('brand')->decoration(Decoration::quickFilter('brand_id')),
            Column::text('tier')->decoration(Decoration::quickFilter('tier')),
            Column::text('plain'),
        )
        ->filter(Filter::select('brand_id')->option(1, 'A'), Filter::select('tier')->option('gold', 'Gold')->can('t.tier'))
        ->authorize([]);
    $row = Row::of(1)
        ->cell('brand', Cell::of('A')->quickFilter('brand_id', 1))
        ->cell('tier', Cell::of('Gold')->quickFilter('tier', 'gold'))
        ->cell('plain', Cell::of('x')->quickFilter('brand_id', 1));
    $bad = Row::of(2)->cell('brand', Cell::of('Z')->quickFilter('brand_id', 9));
    $rows = dataWire($table->visibleData(TableData::of([$row, $bad], TableMeta::paginate(1, 25, 2))))->rows;
    expect($rows[0]->cells->brand->filter->value)->toBe(1)
        ->and(isset($rows[0]->cells->tier->filter))->toBeFalse()
        ->and(isset($rows[0]->cells->plain->filter))->toBeFalse()
        ->and(isset($rows[1]->cells->brand->filter))->toBeFalse();
});

it('cleans the meta of hidden keys and reports them as unknown (Q13)', function (): void {
    $meta = TableMeta::paginate(1, 25, 0)->sort('cost_amount')
        ->filters(['cost' => 5, 'flag' => 'x', 'customer_id' => '7'])
        ->ignored([
            new IgnoredParam('filter[cost]', IgnoreReason::NotAllowed),
            new IgnoredParam('sort', IgnoreReason::NotAllowed, '-cost_amount'),
            new IgnoredParam('filter[flag]', IgnoreReason::NotAllowed),
            new IgnoredParam('page', IgnoreReason::Disabled, '2'),
            new IgnoredParam('filter[nope]', IgnoreReason::Unknown),
        ]);
    $wire = dataWire(orders()->visibleData(TableData::of([], $meta)))->meta;
    expect($wire->sort)->toBe('')
        ->and(array_keys(get_object_vars($wire->filters)))->toBe(['customer_id'])
        ->and(array_map(static fn (object $i): string => $i->reason, $wire->ignored))->toBe(['unknown', 'unknown', 'unknown', 'disabled', 'unknown']);
    foreach ([
        TableMeta::paginate(1, 25, 0)->sort('-phone'),
        TableMeta::paginate(1, 25, 0)->filters(['phone' => '1']),
    ] as $masked) {
        expect(fn () => orders()->visibleData(TableData::of([], $masked)))->toThrow(InvalidPayload::class, 'masked column');
    }
});

it('answers included exactly for the applied includes (D120)', function (): void {
    $query = TableQuery::parseJson(orders(), 'include=lines,payments');
    expect($query->includes)->toBe(['lines']);
    $lines = Table::make('lines')->column(Column::text('sku'), Column::text('price')->can('lines.price'))->authorize([]);
    $related = static fn (int $key): RelatedRow => RelatedRow::forTable($lines, $key, ['sku' => Cell::of("S{$key}"), 'price' => Cell::of('9.99')]);
    $data = TableData::of([orderRow()], $query->meta(1))
        ->include('lines', [[1041, Included::many([$related(3), $related(1), $related(3)])]]);
    $wire = dataWire(orders()->visibleData($data));
    $entries = $wire->included->lines->{'1041'};
    expect(array_map(static fn (object $r): int => $r->key, $entries))->toBe([1, 3])
        ->and(array_keys(get_object_vars($entries[0]->cells)))->toBe(['sku']);
    // Not answering an applied include, or answering one not applied, fails.
    expect(fn () => orders()->visibleData(TableData::of([orderRow()], $query->meta(1))))->toThrow(InvalidPayload::class, 'no `included` entry')
        ->and(fn () => orders()->visibleData(TableData::of([orderRow()], TableQuery::parse(orders(), 'include=lines')->meta(1))->include('lines', [[1041, Included::one(null)]])))->toThrow(InvalidPayload::class, 'not applied')
        ->and(fn () => TableData::of([orderRow()], $query->meta(1))->include('lines', [[9, Included::one(null)]])->toArray())->toThrow(InvalidPayload::class);
    expect(Included::compare(2, 10))->toBe(-1)
        ->and(Included::compare(10, 'a'))->toBe(-1)
        ->and(Included::compare("\u{FF61}", "\u{1F600}"))->toBe(1);
});

it('rewords row confirmations only from sent, unmasked cells (D96)', function (): void {
    $table = orders();
    $row = $table->rowConfirm(orderRow(), 'cancel', static fn (RowNames $names): string => 'Cancel order '.$names->text('number').'?');
    $row = $table->rowConfirm($row, 'archive', static fn (RowNames $names): ?string => $names->text('phone') ?? $names->text('cost') ?? 'Archive #'.$names->key().'?');
    $row = $table->rowConfirm($row, 'refund', static fn (): string => 'hidden');
    $row = $table->rowConfirm($row, 'touch', static fn (): string => 'not confirmed');
    $wire = dataWire($table->visibleData(TableData::of([$row], TableMeta::paginate(1, 25, 1))))->rows[0];
    expect(CanonicalJson::encode($wire->confirms))->toBe(CanonicalJson::encode((object) ['archive' => 'Archive #1041?', 'cancel' => 'Cancel order A-1041?']));
    // A cell changed after the confirm was built: the entry is dropped.
    $changed = $row->cell('number', Cell::of('B-1'));
    $wire = dataWire($table->visibleData(TableData::of([$changed], TableMeta::paginate(1, 25, 1))))->rows[0];
    expect(array_keys(get_object_vars($wire->confirms)))->toBe(['archive']);
    expect(fn () => $table->rowConfirm(orderRow(), 'cancel', static fn (): string => "\u{3000}\u{FEFF}"))->toThrow(InvalidPayload::class, 'blank')
        ->and(fn () => $table->rowConfirm(orderRow(), 'cancel', static fn (): Confirm => Confirm::off()))->toThrow(InvalidPayload::class)
        ->and($table->rowConfirm(orderRow(), 'cancel', static fn (): Confirm => Confirm::dialog("\u{0085}x", 'T'))->confirms)->toHaveKey('cancel');
});

it('links a related page filtered by one record (D90)', function (): void {
    expect(orders()->relatedHref('/orders', 'customer_id', 42))->toBe('/orders?filter%5Bcustomer_id%5D=42&filter%5Bstatus%5D=')
        ->and(orders()->relatedHref('/orders', 'cost', 'x'))->toBeNull()
        ->and(orders()->relatedHref('/orders', 'flag', 'x'))->toBeNull()
        ->and(orders()->relatedHref('/orders?x=1', 'customer_id', 1))->toBeNull()
        ->and(orders()->relatedHref('//evil', 'customer_id', 1))->toBeNull();
});

it('lists the search keys the actor may search', function (): void {
    $table = Table::make('t')
        ->column(Column::text('name'), Column::text('secret')->can('t.secret'), Column::relation('brand')->can('t.brand'))
        ->search(Search::fields('name', 'secret')->relation(SearchRelation::of('brand', 'name')))
        ->authorize([]);
    expect($table->searchKeys())->toBe(['name']);
});

it('reads selection requests and keeps the selection', function (): void {
    foreach (Spec::files('fixtures/selection/defs/request') as $path) {
        $body = Spec::json($path);
        $read = static fn () => SelectionRequest::fromJson($body);
        if (str_contains($path, '/valid/')) {
            expect(CanonicalJson::encode($read()->toArray()))->toBe(CanonicalJson::encode($body), $path);
        } else {
            expect($read)->toThrow(InvalidArgumentException::class);
        }
    }
    $rows = new SelectedRows;
    $rows->apply(SelectionRequest::of('add', [1, 2]))->apply(SelectionRequest::of('remove', ['2']));
    expect($rows->isSelected(1))->toBeTrue()
        ->and($rows->isSelected('2'))->toBeFalse()
        ->and($rows->selection(10)->count)->toBe(1);
    $rows->apply(SelectionRequest::of('all'))->apply(SelectionRequest::of('remove', [3]))->apply(SelectionRequest::of('toggleShowSelected'));
    expect($rows->selection(10)->toArray())->toBe(['count' => 9, 'showSelected' => true])
        ->and(SelectedRows::fromArray($rows->toArray())->toArray())->toBe($rows->toArray())
        ->and(SelectionRequest::of('add', [1, 2, 3])->retain(static fn ($key): bool => $key->value !== 2)->toArray())->toBe(['op' => 'add', 'keys' => [1, 3]])
        ->and(fn () => SelectionRequest::of('add', array_fill(0, 1001, 1)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => SelectionRequest::fromJson(['op' => 'add', 'keys' => [1.5]]))->toThrow(InvalidArgumentException::class);
    $data = orders()->visibleData(TableData::of([], TableMeta::paginate(1, 25, 0)))->selection(new Selection(3, false));
    expect(dataWire($data)->meta->selection->count)->toBe(3)
        ->and(orders()->hasSelection())->toBeFalse();
});

it('reads reorder requests', function (): void {
    foreach (Spec::files('fixtures/table/defs/reorderRequest') as $path) {
        $body = Spec::json($path);
        $read = static fn () => ReorderRequest::fromJson($body);
        if (str_contains($path, '/valid/')) {
            expect(CanonicalJson::encode($read()->toArray()))->toBe(CanonicalJson::encode($body), $path);
        } else {
            expect($read)->toThrow(InvalidArgumentException::class);
        }
    }
    expect(fn () => ReorderRequest::order([1, '1']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ReorderRequest::fromJson(['op' => 'up', 'key' => '../x']))->toThrow(InvalidArgumentException::class)
        ->and(ReorderRequest::down('a')->toArray())->toBe(['op' => 'down', 'key' => 'a']);
});

it('builds every kind of cell the schema knows', function (): void {
    $row = Row::of('row-1')
        ->cell('a', Cell::count(3, '/orders?filter%5Bx%5D=1'))
        ->cell('b', Cell::items([CellItem::of('A4', 4, '/models/4', 'gray')], 7, '/models'))
        ->cell('c', Cell::empty()->media([['id' => 5, 'url' => '/media/5.png', 'thumbnail' => '/media/5-t.png']]))
        ->cell('d', Cell::of(['a', 1, true])->highlight(['a'])->tooltip('t')->popover('p', true)->copy('c')->icon('heroicon-o-x')->color('success')->class('font-bold'))
        ->cell('e', Cell::empty()->props(['done' => 2, 'steps' => 4]))
        ->cell('f', Cell::of(12)->href(null)->id(12)->text('12')->format(TextFormat::Id))
        ->class('')
        ->selectable();
    $table = Table::make('t')->column(...array_map(static fn (string $name): Column => Column::text($name), ['a', 'b', 'c', 'd', 'e', 'f']));
    $wire = dataWire($table->visibleData(TableData::of([$row], TableMeta::paginate(1, 25, 1))));
    expect($wire->rows[0]->cells->f->href)->toBeNull()
        ->and($wire->rows[0]->selectable)->toBeTrue();
});

it('never lets a hidden column ride on a stack name or a twin name', function (): void {
    $stack = Table::make('t')->column(Column::stack('who', Column::text('nick')), Column::text('who')->can('secret.who'))->authorize([]);
    $twin = Table::make('t')->column(Column::text('email'), Column::text('n')->can('x'), Column::stack('s', Column::text('email')->can('t.e')))->authorize([]);
    foreach ([$stack, $twin] as $table) {
        expect(fn () => $table->visibleData(TableData::of([Row::of(1)->cell('who', Cell::of('SECRET'))], TableMeta::paginate(1, 25, 1))))->toThrow(InvalidPayload::class, 'used twice')
            ->and(fn () => $table->toArray())->toThrow(InvalidPayload::class, 'used twice');
    }
    $ok = Table::make('t')->column(Column::stack('who', Column::text('nick'), Column::text('phone')->masked(Mask::phone(2))));
    $row = Row::of(1)->cell('who', Cell::of('x'))->cell('nick', Cell::of('n'))->cell('phone', Cell::of('+380501234567'));
    expect(fn () => $ok->visibleData(TableData::of([$row], TableMeta::paginate(1, 25, 1))))->toThrow(InvalidPayload::class, 'masked column `phone`');
    $row = Row::of(1)->cell('who', Cell::of('x'))->cell('nick', Cell::of('n'));
    expect(array_keys(get_object_vars(dataWire($ok->visibleData(TableData::of([$row], TableMeta::paginate(1, 25, 1))))->rows[0]->cells)))->toBe(['nick']);
});

it('serializes table data only after visibleData', function (): void {
    expect(fn () => TableData::of([orderRow()], TableMeta::paginate(1, 25, 1))->toArray())->toThrow(InvalidPayload::class, 'visibleData')
        ->and(fn () => json_encode(TableData::of([], TableMeta::paginate(1, 25, 0)), JSON_THROW_ON_ERROR))->toThrow(InvalidPayload::class);
});

it('refuses a meta sort or filter by any key of a masked column', function (): void {
    $table = Table::make('t')->column(Column::text('name'), Column::text('phone')->masked(Mask::phone(4)), Column::relation('card')->masked(Mask::full()));
    foreach ([
        TableMeta::paginate(1, 25, 0)->sort('card.number'),
        TableMeta::paginate(1, 25, 0)->search(new SearchState('', ['card.number' => 'x'])),
        TableMeta::paginate(1, 25, 0)->filters(['phone' => 'x']),
    ] as $meta) {
        expect(fn () => $table->visibleData(TableData::of([], $meta)))->toThrow(InvalidPayload::class, 'masked column');
    }
});

it('refuses masked cells with anything but v, masked, class, color and icon', function (Closure $extra): void {
    expect(fn () => $extra(Cell::masked('••••'))->toArray())->toThrow(InvalidPayload::class);
})->with([
    'filter' => [fn (Cell $c) => $c->quickFilter('x', 1)],
    'id' => [fn (Cell $c) => $c->id(1)],
    'highlight' => [fn (Cell $c) => $c->highlight(['a'])],
    'popover' => [fn (Cell $c) => $c->popover('p')],
    'media' => [fn (Cell $c) => $c->media([['id' => 1, 'url' => '/m']])],
    'props' => [fn (Cell $c) => $c->props(['a' => 1])],
    'formatted' => [fn (Cell $c) => $c->formatted('x')],
]);

it('checks media items and confirms at once', function (): void {
    foreach ([
        ['id' => '../x', 'url' => '/ok'],
        ['id' => 1, 'url' => '/ok', 'evil' => '<b>'],
        ['id' => 1, 'url' => '/ok', 'name' => ['x']],
        ['id' => 1, 'url' => '/ok', 'mime' => 'Text/HTML'],
        ['id' => 1, 'url' => '/ok', 'size' => -1],
        ['id' => 1, 'url' => 'javascript:x'],
    ] as $item) {
        expect(fn () => Cell::empty()->media([$item]))->toThrow(InvalidArgumentException::class);
    }
    expect(fn () => Row::of(1)->withConfirm('cancel', Confirm::off(), ['key' => false, 'cells' => []]))->toThrow(InvalidPayload::class)
        ->and(fn () => Row::of(1)->withConfirm('cancel', Confirm::dialog('ok', "\u{2028}"), ['key' => false, 'cells' => []]))->toThrow(InvalidPayload::class, 'title');
    $row = Row::of(1);
    for ($at = 0; $at < 50; $at++) {
        $row = $row->withConfirm("c{$at}", Confirm::text('x'), ['key' => false, 'cells' => []]);
    }
    expect(fn () => $row->withConfirm('c50', Confirm::text('x'), ['key' => false, 'cells' => []]))->toThrow(InvalidPayload::class, '50');
    // A confirm for a command the row does not list, or quoting a cell masked at send time, is dropped.
    $listed = orders()->rowConfirm(orderRow()->buttons('archive'), 'cancel', static fn (): string => 'x');
    expect(isset(dataWire(orders()->visibleData(TableData::of([$listed], TableMeta::paginate(1, 25, 1))))->rows[0]->confirms))->toBeFalse();
    $plain = Table::make('orders')->column(Column::text('number'))->command(Command::rowAction('cancel', 'Cancel')->icon('i-lucide-zap'));
    $quoted = $plain->rowConfirm(Row::of(1)->cell('number', Cell::of('A-1')), 'cancel', static fn (RowNames $n): string => (string) $n->text('number'));
    $masking = Table::make('orders')->column(Column::text('number')->masked(Mask::full()))->command(Command::rowAction('cancel', 'Cancel')->icon('i-lucide-zap'));
    expect(isset(dataWire($masking->visibleData(TableData::of([$quoted->cell('number', Cell::masked(Mask::FULL_MASK))], TableMeta::paginate(1, 25, 1))))->rows[0]->confirms))->toBeFalse();
});

it('links related pages only through filters that take one valid value', function (): void {
    $table = Table::make('t')->column(Column::text('n'))->filter(
        Filter::dateRange('at'),
        Filter::boolean('paid'),
        Filter::select('tier')->option('gold', 'Gold'),
        Filter::select('tags')->option('a', 'A')->multiple(),
    );
    expect($table->relatedHref('/t', 'at', '2026-01-01'))->toBeNull()
        ->and($table->relatedHref('/t', 'paid', 1))->toBeNull()
        ->and($table->relatedHref('/t', 'tier', 'silver'))->toBeNull()
        ->and($table->relatedHref('/t#x', 'tier', 'gold'))->toBeNull()
        ->and($table->relatedHref('/t', 'tags', 'a'))->toBe('/t?filter%5Btags%5D%5B%5D=a');
});

it('reads request bodies decoded as objects', function (): void {
    expect(SelectionRequest::fromJson(json_decode('{"op":"add","keys":[1,"b"]}'))->toArray())->toBe(['op' => 'add', 'keys' => [1, 'b']])
        ->and(fn () => SelectionRequest::fromJson(json_decode('{"op":"add","keys":null}')))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ReorderRequest::fromJson(json_decode('{"op":"up","key":1,"keys":[1,2]}')))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ReorderRequest::fromJson(['op' => 'order', 'keys' => range(1, 501)]))->toThrow(InvalidArgumentException::class)
        ->and(ReorderRequest::fromJson(['op' => 'order', 'keys' => range(1, 500)])->keys)->toHaveCount(500)
        ->and(fn () => SelectionRequest::fromJson(['op' => 'add', 'keys' => range(1, 1001)]))->toThrow(InvalidArgumentException::class);
});

it('drops hidden include names and checks entries', function (): void {
    $table = orders();
    $all = Table::make('orders')->column(Column::text('number'))->include('lines', 'payments');
    $query = TableQuery::parseJson($all, 'include=lines,payments');
    $data = TableData::of([Row::of(1)], $query->meta(1))
        ->include('lines', [[1, Included::one(null)]])
        ->include('payments', [[1, Included::many([])]]);
    $narrow = Table::make('orders')->column(Column::text('number'))->include('lines', TableInclude::of('payments')->can('p'))->authorize([]);
    expect(array_keys(get_object_vars(dataWire($narrow->visibleData($data))->included)))->toBe(['lines'])
        ->and(fn () => TableData::of([Row::of(1)], $query->meta(1))->include('lines', [[1, 'x']]))->toThrow(InvalidArgumentException::class)
        ->and(count(Included::many(array_map(static fn (int $k): RelatedRow => RelatedRow::forTable($all, $k, []), range(1, 150)))->value))->toBe(100);
    expect($table->hasSelection())->toBeFalse();
});
