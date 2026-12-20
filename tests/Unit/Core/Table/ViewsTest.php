<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Filter;
use Xite\Xitekit\Core\Table\IgnoredParam;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableView;
use Xite\Xitekit\Core\Table\TableViews;
use Xite\Xitekit\Core\Table\ViewRefusal;
use Xite\Xitekit\Core\Table\ViewRequest;
use Xite\Xitekit\Core\Table\ViewSaveResponse;
use Xite\Xitekit\Core\Table\ViewState;
use Xite\Xitekit\Tests\Support\Spec;

/** @param list<string> $abilities */
function viewsTable(array $abilities = []): Table
{
    return Table::make('items')
        ->column(
            Column::text('name')->sortable(),
            Column::text('status')->filterable(),
            Column::text('phone')->masked(Mask::phone(4))->sortable(),
            Column::text('code')->filterable()->sortable()->can('items.code'),
        )
        ->filter(Filter::text('status'), Filter::text('code')->can('items.code'))
        ->sort('name', 'name', 'phone', 'code')
        ->views(TableViews::make()->max(3))
        ->authorize($abilities);
}

/** @param list<IgnoredParam> $ignored */
function viewIgnoredWire(array $ignored): array
{
    return array_map(static fn (IgnoredParam $one): array => $one->toArray(), $ignored);
}

it('knows the keys a view may hold', function (string $key, bool $valid): void {
    expect(ViewState::isKey($key))->toBe($valid);
})->with([
    ['filter[a]', true], ['filter[a][]', true], ['filter[a][from]', true], ['search', true], ['search[a.b]', true], ['strict', true], ['sort', true], ['perPage', true],
    ['page', false], ['filter', false], ['filter[]', false], ['filter[a][b][c]', false], ['search[]', false], ['selection', false], ['include', false], ['w.filter[a]', false],
]);

it('trims names and checks ids', function (): void {
    expect(ViewState::cleanName("  Drafts \u{A0}"))->toBe('Drafts')
        ->and(ViewState::cleanName('   '))->toBeNull()
        ->and(ViewState::cleanName("a\u{7}b"))->toBeNull()
        ->and(ViewState::cleanName(str_repeat('x', 61)))->toBeNull()
        ->and(ViewState::cleanName(str_repeat('ж', 60)))->toBe(str_repeat('ж', 60))
        ->and(ViewState::isId('abcdefghijklmnop'))->toBeTrue()
        ->and(ViewState::isId('short'))->toBeFalse()
        ->and(ViewState::isId("abcdefghijklmnop\n"))->toBeFalse()
        ->and(ViewState::isId(ViewState::newId()))->toBeTrue()
        ->and(ViewState::newId())->not->toBe(ViewState::newId());
});

it('limits the state as item 4 does', function (): void {
    expect(ViewState::problem([['sort', 'name']]))->toBeNull()
        ->and(ViewState::problem([['sort', "na\0me"]]))->not->toBeNull()
        ->and(ViewState::problem([['', 'x']]))->not->toBeNull()
        ->and(ViewState::reduce(viewsTable(), [['sort', 'name,-name']])->kept)->toBe([['sort', 'name']])
        ->and(ViewState::problem([['filter[a]', " draft\n"]]))->toBeNull()
        ->and(ViewState::problem(array_fill(0, 101, ['sort', 'name'])))->not->toBeNull()
        ->and(ViewState::problem([['filter[a]', str_repeat('b', 1001)]]))->not->toBeNull()
        ->and(ViewState::problem(array_fill(0, 5, ['filter[a]', str_repeat('b', 1000)])))->not->toBeNull();
});

it('reads save and update bodies, 400 for a malformed one', function (): void {
    $save = ViewRequest::save(CanonicalJson::decode('{"name":"  Drafts ","state":[["sort","name"]],"default":true}'));
    expect($save->name)->toBe('Drafts')->and($save->state)->toBe([['sort', 'name']])->and($save->default)->toBeTrue();
    expect(ViewRequest::update(CanonicalJson::decode('{"default":false}'))->name)->toBeNull();
    foreach (['[]', '"x"', '{"name":"a","state":[],"default":"yes"}'] as $body) {
        expect(fn () => ViewRequest::save(json_decode($body)))->toThrow(fn (ViewRefusal $refusal) => expect($refusal->errors)->toBeNull());
    }
    expect(fn () => ViewRequest::update(json_decode('{}')))->toThrow(fn (ViewRefusal $refusal) => expect($refusal->errors)->toBeNull());
    expect(fn () => ViewRequest::save(json_decode('{"state":{"a":"b"}}')))->toThrow(fn (ViewRefusal $refusal) => expect(array_keys($refusal->errors?->errors() ?? []))->toBe(['name', 'state']));
    expect(fn () => ViewRequest::save(json_decode('{"name":"a","state":[["sort",1]]}')))->toThrow(ViewRefusal::class);
});

it('keeps only the pairs valid for the actor, hidden keys as unknown', function (): void {
    $state = [['filter[status]', 'draft'], ['filter[code]', 'AC'], ['sort', '-code,name,name,phone'], ['page', '2'], ['filter[phone]', '+380'], ['include', 'x'], ['perPage', '10']];
    $reduced = ViewState::reduce(viewsTable(), $state);
    expect($reduced->kept)->toBe([['filter[status]', 'draft'], ['sort', 'name']])
        ->and(viewIgnoredWire($reduced->ignored))->toBe([
            ['param' => 'filter[code]', 'reason' => 'unknown'],
            ['param' => 'sort', 'value' => '-code', 'reason' => 'unknown'],
            ['param' => 'sort', 'value' => 'phone', 'reason' => 'masked'],
            ['param' => 'page', 'value' => '2', 'reason' => 'not_allowed'],
            ['param' => 'filter[phone]', 'reason' => 'masked'],
            ['param' => 'include', 'reason' => 'unknown'],
            ['param' => 'perPage', 'value' => '10', 'reason' => 'disabled'],
        ]);
    expect(ViewState::reduce(viewsTable(['items.code']), $state)->kept)->toBe([['filter[status]', 'draft'], ['filter[code]', 'AC'], ['sort', '-code,name']]);
});

it('answers views and the default state as the schema says', function (): void {
    $table = viewsTable();
    $view = TableView::reduced($table, 'abcdefghijklmnop', 'Drafts', true, [['filter[status]', 'draft'], ['filter[code]', 'AC']]);
    expect($view->state)->toBe([['filter[status]', 'draft']]);
    $wire = CanonicalJson::decode(CanonicalJson::encode(new ViewSaveResponse($view, ViewState::reduce($table, [['page', '1']])->ignored)->toArray()));
    expect(Spec::errors('table', 'viewSaveResponse', $wire))->toBe([]);
    $schema = CanonicalJson::decode(CanonicalJson::encode(Table::make('items')->column(Column::text('name'), Column::text('code')->filterable()->can('items.code'))->filter(Filter::text('code')->can('items.code'))
        ->views(TableViews::make()->defaultState([['filter[code]', 'AC']]))->authorize([])->toArray()));
    expect($schema->views)->toEqual(new stdClass);
    expect(fn () => TableView::reduced($table, 'short', 'x', false, []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => TableViews::make()->max(51))->toThrow(InvalidArgumentException::class);
});
