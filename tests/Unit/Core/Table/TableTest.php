<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\Breadcrumb;
use Xite\Xitekit\Core\Confirm;
use Xite\Xitekit\Core\Dashboard\Dashboard;
use Xite\Xitekit\Core\Dashboard\Widget;
use Xite\Xitekit\Core\Detail\Detail;
use Xite\Xitekit\Core\FormRef;
use Xite\Xitekit\Core\FormRefMode;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\Table\BadgeVariant;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\ColumnType;
use Xite\Xitekit\Core\Table\Command;
use Xite\Xitekit\Core\Table\Decoration;
use Xite\Xitekit\Core\Table\Display;
use Xite\Xitekit\Core\Table\Filter;
use Xite\Xitekit\Core\Table\Pagination;
use Xite\Xitekit\Core\Table\PaginationMode;
use Xite\Xitekit\Core\Table\Search;
use Xite\Xitekit\Core\Table\SearchRelation;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableData;
use Xite\Xitekit\Core\Table\TableMeta;
use Xite\Xitekit\Core\Table\TextFormat;
use Xite\Xitekit\Core\Target;
use Xite\Xitekit\Tests\Support\Spec;

/** The payload as the client reads it, checked against the vendored schema. */
function wire(Table $table): mixed
{
    $value = CanonicalJson::decode(CanonicalJson::encode($table->toArray()));
    expect(Spec::errors('table', null, $value))->toBe([]);

    return $value;
}

function itemsTable(): Table
{
    return Table::make('admin.items')
        ->title('Items')
        ->column(
            Column::checkbox(),
            Column::text('id', TextFormat::Id)->title('ID')->sortable()->width(1),
            Column::media('logo', Display::Image)->thumbnail('thumb'),
            Column::text('name')->title('Name')->sortable('name')->class('font-bold')->searchable(),
            Column::relation('brand')->title('Brand')->sortable('brand_id')->filterable('brand_id')->modal(FormRef::to('admin.brands.modal-form')),
            Column::relationMany('models', 5)->title('Models')->sortable('models_count')->variant(BadgeVariant::Outline),
            Column::text('price', TextFormat::Money)->title('Price')->sortable('price_amount')
                ->formatOptions(hideZero: true, showSign: false)
                ->decoration(Decoration::copy())->decoration(Decoration::icon('heroicon-o-banknotes', 'start')),
            Column::text('phone', TextFormat::Phone)->title('Phone')->masked(Mask::phone(4))->revealable(),
            Column::text('created_at', TextFormat::Datetime)->title('Created')->sortable()->formatOptions(pattern: 'dd.MM.yyyy HH:mm'),
            Column::actions(),
        )
        ->filter(Filter::asyncSelect('brand_id', 'brand_id')->placeholder('Brands')->searchable()->size(2)->fillOnCreate())
        ->search(Search::fields('name')->allowlist('name')->strictToggle()->placeholder('Search'))
        ->sort('-id', 'id', 'name', 'brand_id', 'models_count', 'price_amount', 'created_at')
        ->pagination(Pagination::of(25, [25, 50, 100], PaginationMode::Numbered))
        ->command(
            Command::link('create', 'Create', '/admin/items/create')->icon('i-lucide-zap')->target(Target::Self),
            Command::rowModal('edit', 'Edit', FormRef::to('admin.items.edit-form')->mode(FormRefMode::Modal))->icon('heroicon-o-pencil'),
            Command::rowAction('archive', 'Archive')->icon('i-lucide-zap')->confirm(Confirm::dialog('It will be hidden from lists.', 'Archive item?', danger: true)),
            Command::bulk('publish', 'Publish')->icon('i-lucide-zap')->confirm('Publish selected items?')->realtime(),
        )
        ->selectable()
        ->can('create', true)
        ->can('delete', false)
        ->breadcrumbs(Breadcrumb::of('Admin', '/admin'), Breadcrumb::of('Items'))
        ->i18n('xitekit');
}

it('builds the minimal table fixture byte for byte', function (): void {
    $table = Table::make('admin.tags')->column(Column::text('name'));

    expect(CanonicalJson::encode($table->toArray()))->toBe(Spec::read('fixtures/table/valid/minimal.json'));
});

it('builds a full table that passes the schema and the rules', function (): void {
    $wire = wire(itemsTable());

    expect($wire->columns)->toHaveCount(10)
        ->and($wire->filters[0]->source->options)->toBe('brand_id')
        ->and($wire->actions[0]->realtime)->toBeTrue()
        ->and($wire->buttons->row[1]->confirm->danger)->toBeTrue()
        ->and($wire->pagination->perPageOptions)->toBe([25, 50, 100]);
});

it('refuses a command without an icon, also one its gate hides (D251)', function (): void {
    $bare = static fn (): Command => Command::rowAction('archive', 'Archive');
    $message = 'command `archive`: every command needs an icon, set it with `->icon(..)` (D251)';

    expect(fn () => Table::make('items')->column(Column::text('name'))->command($bare())->toArray())
        ->toThrow(InvalidPayload::class, "table `items`: {$message}")
        ->and(fn () => Table::make('items')->column(Column::text('name'))->command($bare()->can('items.archive'))->authorize([])->toArray())
        ->toThrow(InvalidPayload::class, $message)
        ->and(fn () => Table::make('items')->column(Column::text('name'))->selectable()->command(Command::bulk('archive', 'Archive'))->toArray())
        ->toThrow(InvalidPayload::class, $message)
        ->and(fn () => Detail::make('items.show', 'Item', '/_xk/items/1', 1)->button(Command::globalAction('archive', 'Archive'))->toArray())
        ->toThrow(InvalidPayload::class, "detail `items.show`: {$message}")
        ->and(fn () => Dashboard::make('home')->button(Command::link('archive', 'Archive', '/archive')->can('p'))->authorize([])->toArray())
        ->toThrow(InvalidPayload::class, "dashboard `home`: {$message}")
        ->and(fn () => $bare()->toWire())->toThrow(InvalidPayload::class, $message)
        ->and(fn () => Dashboard::make('home')->widget(Widget::table('items', Table::make('items')->column(Column::text('name'))->command($bare()), TableData::of([], TableMeta::paginate(1, 5, 0))))->toArray())
        ->toThrow(InvalidPayload::class, $message)
        ->and(Command::rowAction('archive', 'Archive')->icon('i-lucide-archive')->problem())->toBeNull()
        ->and(Command::rowAction('archive', 'Archive')->iconFromPayload(null)->problem())->toBeNull()
        ->and(Command::rowAction('archive', 'Archive')->iconFromPayload('i-lucide-archive')->toWire()['icon'])->toBe('i-lucide-archive');
});

it('leaves out a hidden column with its filter, sort and search keys', function (): void {
    $table = Table::make('items')
        ->column(
            Column::text('name')->sortable(),
            Column::relation('brand')->sortable('brand_id')->filterable('brand_id')->can('brands.view'),
        )
        ->filter(Filter::asyncSelect('brand_id', 'brands'), Filter::text('name')->resetOnChange('brand_id'))
        ->search(Search::fields('name')->relation(SearchRelation::of('brand', 'title')))
        ->sort('brand_id,name', 'name', 'brand_id')
        ->authorize([]);
    $wire = wire($table);

    expect(array_map(fn (object $column): string => $column->name, $wire->columns))->toBe(['name'])
        ->and(array_map(fn (object $filter): string => $filter->name, $wire->filters))->toBe(['name'])
        ->and($wire->filters[0]->resetOnChange)->toBe([])
        ->and($wire->sort->allowed)->toBe(['name'])
        ->and(property_exists($wire->sort, 'default'))->toBeFalse()
        ->and($wire->search->relations)->toBe([]);

    $allowed = wire($table->authorize(['brands.view']));
    expect($allowed->columns)->toHaveCount(2)
        ->and(wire($table->authorize([]))->columns)->toHaveCount(1);
});

it('leaves out the keys of a hidden stack child', function (): void {
    $wire = wire(Table::make('t')
        ->column(Column::text('name'), Column::stack('s', Column::text('title'), Column::text('salary')->can('x')->filterable()))
        ->filter(Filter::number('salary'))
        ->sort('-salary', 'salary', 'name')
        ->search(Search::fields('name', 'salary')->allowlist('salary'))
        ->authorize([]));

    expect(property_exists($wire, 'filters'))->toBeFalse()
        ->and($wire->sort->allowed)->toBe(['name'])
        ->and(property_exists($wire->sort, 'default'))->toBeFalse()
        ->and($wire->search->fields)->toBe(['name'])
        ->and($wire->search->allowlist)->toBe([])
        ->and($wire->columns[1]->columns)->toHaveCount(1);
});

it('keeps a gate per table for a shared column', function (): void {
    $cost = Column::text('cost')->can('cost.view');
    Table::make('a')->column(Column::text('name'), $cost)->authorize(['cost.view'])->toArray();

    expect(fn () => Table::make('b')->column(Column::text('name'), $cost)->toArray())->toThrow(UnresolvedPermission::class);
});

it('hides a stack without a visible child also without authorize', function (): void {
    $wire = wire(Table::make('t')->column(Column::text('a'), Column::stack('s', Column::text('b')->visibleIf(false))));

    expect($wire->columns)->toHaveCount(1);
});

it('drops a quick filter whose filter of that name is hidden', function (): void {
    $wire = wire(Table::make('t')
        ->column(Column::text('st')->decoration(Decoration::quickFilter('st')))
        ->filter(Filter::select('st')->option('a', 'A')->visibleIf(false), Filter::boolean('st')));

    expect(property_exists($wire->columns[0], 'decorations'))->toBeFalse();
});

it('keeps a column filterable only while its filter is sent', function (): void {
    $table = Table::make('items')
        ->column(Column::text('status')->filterable())
        ->filter(Filter::select('status')->option('open', 'Open')->can('status.filter'));

    $hidden = wire((clone $table)->authorize([]));
    $shown = wire((clone $table)->authorize(['status.filter']));

    expect(property_exists($hidden->columns[0], 'filterable'))->toBeFalse()
        ->and(property_exists($hidden, 'filters'))->toBeFalse()
        ->and($shown->columns[0]->filterable)->toBeTrue();
});

it('drops a quick filter whose filter is not sent', function (): void {
    $table = Table::make('items')
        ->column(Column::text('brand')->decoration(Decoration::quickFilter('brand_id')))
        ->filter(Filter::select('brand_id')->option(1, 'Acme')->visibleIf(false));

    expect(property_exists(wire($table)->columns[0], 'decorations'))->toBeFalse();
});

it('refuses an unresolved permission instead of leaking the entry', function (): void {
    Table::make('items')->column(Column::text('name'), Column::text('cost')->can('cost.view'))->toArray();
})->throws(UnresolvedPermission::class, 'cost.view');

it('hides a stack whose children are all hidden', function (): void {
    $table = Table::make('items')->column(
        Column::text('name'),
        Column::stack('contact', Column::text('email')->can('contact.view'), Column::text('city')->can('contact.view')),
    )->authorize([]);

    expect(wire($table)->columns)->toHaveCount(1);
});

it('refuses what breaks a secure default', function (Closure $build, string $message): void {
    expect(fn () => $build()->toArray())->toThrow(InvalidPayload::class, $message);
})->with([
    'secret column' => [fn () => Table::make('t')->column(Column::text('api_key')), 'looks like a secret'],
    'secret filter' => [fn () => Table::make('t')->column(Column::text('name'))->filter(Filter::text('access_token')), 'looks like a secret'],
    'secret sort key' => [fn () => Table::make('t')->column(Column::text('name'))->sort(null, 'password_hash'), 'looks like a secret'],
    'secret search key' => [fn () => Table::make('t')->column(Column::text('name'))->search(Search::fields('name', 'otp')), 'looks like a secret'],
    'masked sortable' => [fn () => Table::make('t')->column(Column::text('phone')->masked(Mask::full())->sortable()), 'must not be sortable'],
    'masked copy' => [fn () => Table::make('t')->column(Column::text('phone')->masked(Mask::full())->decoration(Decoration::copy())), 'copy'],
    'masked in sort' => [fn () => Table::make('t')->column(Column::text('phone')->masked(Mask::full()))->sort('phone', 'phone'), 'masked column `phone`'],
    'masked in search' => [fn () => Table::make('t')->column(Column::text('phone')->masked(Mask::full()))->search(Search::fields('phone')), 'masked column `phone`'],
    'filter on masked' => [fn () => Table::make('t')->column(Column::text('phone')->masked(Mask::full()))->filter(Filter::text('phone')), 'cannot have a filter'],
    'revealable unmasked' => [fn () => Table::make('t')->column(Column::text('note')->revealable()), 'revealable but not masked'],
    'hidden cell twin' => [fn () => Table::make('t')->column(Column::text('cost')->visibleIf(false), Column::stack('info', Column::text('cost'))), 'used twice'],
    'engine over gated' => [fn () => Table::make('t')->column(Column::text('name')->can('x'))->search(Search::fields('name')->engine())->authorize(['x']), 'is gated'],
    'engine over sensitive' => [fn () => Table::make('t')->column(Column::text('email')->sensitive())->search(Search::fields('email')->engine()), 'is sensitive'],
    'engine with exact' => [fn () => Table::make('t')->column(Column::text('name'))->search(Search::fields('name')->exact('name')->engine()), 'hybrid mode'],
    'undeclared search key' => [fn () => Table::make('t')->column(Column::text('name'))->search(Search::fields('name')->allowlist('sku')), 'not in fields'],
    'no visible column' => [fn () => Table::make('t')->column(Column::text('name')->visibleIf(false)), 'no visible column'],
    'duplicate row command' => [fn () => Table::make('t')->column(Column::text('name'))->command(Command::rowAction('go', 'Go')->icon('i-lucide-zap'), Command::rowAction('go', 'Again')->icon('i-lucide-zap')), 'listed twice'],
    'stack without children' => [fn () => Table::make('t')->column(Column::text('a'), Column::of(ColumnType::Stack, 's')), 'needs child'],
    'secret column sort key without sort' => [fn () => Table::make('t')->column(Column::text('a')->sortable('password_hash')), 'looks like a secret'],
    'masked relation path in search' => [fn () => Table::make('t')->column(Column::relation('owner')->masked(Mask::full()))->search(Search::fields()->relation(SearchRelation::of('owner', 'email'))), 'masked column `owner`'],
    'masked stack' => [fn () => Table::make('t')->column(Column::stack('s', Column::text('a'))->masked(Mask::full())), 'mask its children'],
    'filter default off the options' => [fn () => Table::make('t')->column(Column::text('name'))->filter(Filter::select('status')->option('a', 'A')->default('b')), 'D36'],
]);

it('marks a name cleared with notSecret', function (): void {
    $table = Table::make('t')->column(Column::text('token_count')->notSecret()->sortable());

    expect(wire($table)->columns[0]->name)->toBe('token_count');
});

it('sends sortableRows only in the default order this actor may use', function (): void {
    $table = Table::make('t')
        ->column(Column::dragHandle(), Column::text('name'), Column::text('position')->can('order.view'))
        ->sort('position', 'position')
        ->sortableRowsBy('position');

    expect(property_exists(wire((clone $table)->authorize([])), 'sortableRows'))->toBeFalse()
        ->and(wire((clone $table)->authorize(['order.view']))->sortableRows)->toBeTrue()
        ->and((clone $table)->authorize(['order.view'])->reorderProblem('position'))->toBeNull()
        ->and((clone $table)->authorize([])->reorderProblem('position'))->toContain('not usable');
});

it('refuses arguments that break the schema at once', function (Closure $build): void {
    expect($build)->toThrow(InvalidArgumentException::class);
})->with([
    'bad table id' => [fn () => Table::make('Items')],
    'bad column name' => [fn () => Column::text('first-name')],
    'width 13' => [fn () => Column::text('a')->width(13)],
    'stack of actions' => [fn () => Column::stack('s', Column::actions())],
    'chips on media' => [fn () => Column::media('m', Display::Chips)],
    'keyless row modal' => [fn () => Command::rowModal('edit', 'Edit', FormRef::to('f')->keyless())->icon('i-lucide-zap')],
    'bad command key' => [fn () => Command::rowAction('Edit', 'Edit')->icon('i-lucide-zap')],
    'external link' => [fn () => Command::link('go', 'Go', 'https://example.com')->icon('i-lucide-zap')],
    'secret fill key' => [fn () => FormRef::to('f')->fill('password', 'x')],
    'secret prop' => [fn () => Column::component('c', 'Chart')->props(['config' => ['api_key' => 'x']])],
    'per page 501' => [fn () => Pagination::of(501)],
    'range multiple' => [fn () => Filter::dateRange('d')->multiple()],
    'unsafe option' => [fn () => Filter::select('s')->option(2 ** 53, 'big')],
    'secret fillFrom key' => [fn () => FormRef::to('f')->fillFrom('password', 'name')],
    'secret prop behind JsonSerializable' => [fn () => Column::component('c', 'Chart')->props(['cfg' => new class implements JsonSerializable
    {
        public function jsonSerialize(): array
        {
            return ['api_key' => 'sk_live'];
        }
    }])],
]);
