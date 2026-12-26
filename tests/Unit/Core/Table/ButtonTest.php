<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Core\Notifications\Toast;
use Xite\Xitekit\Core\Notifications\ToastType;
use Xite\Xitekit\Core\Table\ButtonCall;
use Xite\Xitekit\Core\Table\ButtonRefusal;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Command;
use Xite\Xitekit\Core\Table\CommandResponse;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Tests\Support\Spec;

it('routes a button call to the row or the global action of its key (D39)', function (): void {
    $table = Table::make('items')->column(Column::text('name'))->command(
        Command::rowAction('archive', 'Archive')->icon('i-lucide-zap'),
        Command::rowAction('both', 'Both')->icon('i-lucide-zap'),
        Command::globalAction('both', 'Both')->icon('i-lucide-zap'),
        Command::rowLink('open', 'Open')->icon('i-lucide-zap'),
        Command::rowAction('purge', 'Purge')->icon('i-lucide-zap')->can('items.purge'),
        Command::bulk('publish', 'Publish')->icon('i-lucide-zap'),
    );
    expect(fn () => $table->buttonCall('purge', true))->toThrow(UnresolvedPermission::class);
    $table->authorize([]);
    $call = $table->buttonCall('archive', true);
    expect($call)->toBeInstanceOf(ButtonCall::class)
        ->and($call instanceof ButtonCall && $call->forRow && $call->command->key === 'archive')->toBeTrue()
        ->and($table->buttonCall('archive', false))->toBe(ButtonRefusal::RowKeyMissing)
        ->and($table->buttonCall('both', true) instanceof ButtonCall && $table->buttonCall('both', true)->forRow)->toBeTrue()
        ->and($table->buttonCall('both', false) instanceof ButtonCall && ! $table->buttonCall('both', false)->forRow)->toBeTrue()
        ->and($table->buttonCall('open', true))->toBe(ButtonRefusal::NotFound)
        ->and($table->buttonCall('purge', true))->toBe(ButtonRefusal::NotFound)
        ->and($table->buttonCall('publish', true))->toBe(ButtonRefusal::NotFound)
        ->and($table->buttonCall('nope', false))->toBe(ButtonRefusal::NotFound);
});

it('lands a command call on the table page or its own return (D40)', function (): void {
    expect(Href::landing('/items?page=2', null))->toBe('/items')
        ->and(Href::landing('/items', '/items?sort=name&page=3'))->toBe('/items?sort=name&page=3')
        ->and(Href::landing('/items', '/other?page=3'))->toBe('/items')
        ->and(Href::landing('/items', 'https://example.com/items'))->toBe('/items')
        ->and(Href::landing('/items', '//example.com/items'))->toBe('/items')
        ->and(Href::landing('/items', '/items/../admin'))->toBe('/items')
        ->and(fn () => Href::landing('items', null))->toThrow(InvalidArgumentException::class);
});

it('writes buttonResponse bodies', function (): void {
    $toast = Toast::make('done', ToastType::Success, 'Archived.');
    $answer = CommandResponse::make()->redirectTo('/items/1')->notify($toast);
    expect(json_encode(CommandResponse::make()))->toBe('{}')
        ->and(Spec::errors('command', 'buttonResponse', json_decode((string) json_encode($answer))))->toBe([])
        ->and($answer->toArray()['redirect'])->toBe('/items/1')
        ->and(fn () => CommandResponse::make()->redirectTo('https://example.com/'))->toThrow(InvalidArgumentException::class);
});
