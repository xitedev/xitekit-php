<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Detail\ChangeItem;
use Xite\Xitekit\Core\Detail\DetailItem;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\FormStep;
use Xite\Xitekit\Core\Name;
use Xite\Xitekit\Core\Table\Cell;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Filter;
use Xite\Xitekit\Core\Table\Row;
use Xite\Xitekit\Core\Table\Search;
use Xite\Xitekit\Core\Table\Table;

enum NameTestColumn: string
{
    case Name = 'name';
    case Status = 'status';
    case CreatedAt = 'created_at';
    case CurrentPassword = 'current_password';
}

enum NameTestNumbered: int
{
    case One = 1;
}

it('builds the same table from enum cases as from strings (XIT-571)', function (): void {
    $table = static fn (bool $typed): array => Table::make('products')->endpoint('/_xk/table/products')
        ->column(
            Column::text($typed ? NameTestColumn::Name : 'name')->sortable()->filterable($typed ? NameTestColumn::Status : 'status'),
            Column::badge($typed ? NameTestColumn::Status : 'status'),
        )
        ->filter(Filter::select($typed ? NameTestColumn::Status : 'status')->option('draft', 'Draft')->resetOnChange($typed ? NameTestColumn::Name : 'name'))
        ->search(Search::fields($typed ? NameTestColumn::Name : 'name'))
        ->sort($typed ? NameTestColumn::CreatedAt : 'created_at', ...($typed ? [NameTestColumn::Name, NameTestColumn::CreatedAt] : ['name', 'created_at']))
        ->toArray();

    expect($table(true))->toBe($table(false));
});

it('builds the same form, items and rows from enum cases as from strings', function (): void {
    $form = static fn (bool $typed): array => Form::make('products', '/_xk/form/products')
        ->field(Field::text($typed ? NameTestColumn::Name : 'name')->dependsOn([$typed ? NameTestColumn::Status : 'status']))
        ->field(Field::text($typed ? NameTestColumn::Status : 'status'))
        ->step(FormStep::of('one', 'One', [$typed ? NameTestColumn::Name : 'name']))
        ->step(FormStep::of('two', 'Two', [$typed ? NameTestColumn::Status : 'status']))
        ->value($typed ? NameTestColumn::Name : 'name', 'Widget')
        ->toArray();

    expect($form(true))->toEqual($form(false))
        ->and(DetailItem::make(NameTestColumn::Name, 'Name', Cell::of('A'))->toWire())->toBe(DetailItem::make('name', 'Name', Cell::of('A'))->toWire())
        ->and(ChangeItem::masked(NameTestColumn::Name, 'Name'))->toEqual(ChangeItem::masked('name', 'Name'))
        ->and(Row::of(1)->cell(NameTestColumn::Name, Cell::of('A'))->jsonSerialize())->toEqual(Row::of(1)->cell('name', Cell::of('A'))->jsonSerialize())
        ->and(Name::all([NameTestColumn::Name, 'note']))->toBe(['name', 'note']);
});

it('keeps name-dependent defaults for enum names', function (): void {
    expect(Field::password(NameTestColumn::CurrentPassword)->get('autocomplete'))->toBe('current-password')
        ->and(Search::fields('name')->allowlist(NameTestColumn::Name)->allowlisted())->toBe(['name']);
});

it('refuses an int-backed enum case as a name', function (): void {
    expect(static fn () => Column::text(NameTestNumbered::One))->toThrow(InvalidArgumentException::class, 'int-backed');
});
