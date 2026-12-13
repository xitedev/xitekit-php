<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\Money\Money;
use Xite\Xitekit\Core\Phone;
use Xite\Xitekit\Core\Table\AuditEntry;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\RevealRequest;
use Xite\Xitekit\Core\Table\RevealResponse;
use Xite\Xitekit\Core\Table\Table;

it('reads exactly {key, column}', function (): void {
    expect(RevealRequest::fromJson(json_decode('{"column":"phone","key":7}'))->toArray())->toBe(['key' => 7, 'column' => 'phone'])
        ->and(RevealRequest::fromJson(json_decode('{"key":"a-1","column":"phone"}'))->key->value)->toBe('a-1');
    foreach (['[]', '{"key":7}', '{"key":7,"column":"a b"}', '{"key":"../x","column":"phone"}', '{"key":1.5,"column":"phone"}', '{"key":7,"column":"phone","x":1}', '["key","column"]'] as $body) {
        expect(fn () => RevealRequest::fromJson(json_decode($body)))->toThrow(InvalidArgumentException::class);
    }
});

it('answers only values reveal.schema.json allows', function (): void {
    expect(RevealResponse::of(null)->toArray())->toBe(['value' => null])
        ->and(RevealResponse::of(new Phone('+380501234567', 'UA'))->toArray())->toBe(['value' => ['number' => '+380501234567', 'country' => 'UA']])
        ->and(RevealResponse::of(Money::of('12.50', 'USD'))->toArray()['value'])->toBeArray()
        ->and(fn () => RevealResponse::of(PHP_INT_MAX))->toThrow(InvalidArgumentException::class);
});

it('writes an audit entry only when it fits the schema', function (): void {
    $request = RevealRequest::of(3, 'phone');
    expect(AuditEntry::reveal(2, 'items', $request, '2026-12-04T12:00:00Z')->toArray())
        ->toBe(['action' => 'reveal', 'actor' => 2, 'resource' => 'items', 'key' => 3, 'column' => 'phone', 'at' => '2026-12-04T12:00:00Z'])
        ->and(fn () => AuditEntry::reveal(2, 'Items', $request, '2026-12-04T12:00:00Z'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AuditEntry::reveal(2, 'items', $request, '2026-12-04 12:00:00'))->toThrow(InvalidArgumentException::class);
});

it('offers a reveal target only for a sent, masked, revealable column', function (): void {
    $table = Table::make('items')->column(
        Column::text('name'),
        Column::text('phone')->masked(Mask::phone(4))->revealable(),
        Column::text('code')->masked(Mask::full()),
        Column::text('secret')->masked(Mask::full())->revealable()->can('items.secret.view'),
        Column::stack('contact', Column::text('email')->masked(Mask::partial(3))->revealable()),
        Column::stack('hidden_stack', Column::text('fax')->masked(Mask::partial(3))->revealable())->can('items.fax.view'),
        Column::stack('mixed', Column::text('label'), Column::text('pager')->masked(Mask::partial(3))->revealable()->can('items.pager.view')),
    )->authorize([]);
    expect($table->revealableColumn('phone')?->name)->toBe('phone')
        ->and($table->revealableColumn('email')?->name)->toBe('email')
        ->and($table->revealableColumn('name'))->toBeNull()
        ->and($table->revealableColumn('code'))->toBeNull()
        ->and($table->revealableColumn('secret'))->toBeNull()
        ->and($table->revealableColumn('contact'))->toBeNull()
        ->and($table->revealableColumn('fax'))->toBeNull()
        ->and($table->revealableColumn('pager'))->toBeNull()
        ->and($table->revealableColumn('nope'))->toBeNull();
});
