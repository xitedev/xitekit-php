<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Command;
use Xite\Xitekit\Core\Table\RunId;
use Xite\Xitekit\Core\Table\RunProgress;
use Xite\Xitekit\Core\Table\RunRequest;
use Xite\Xitekit\Core\Table\RunStarted;
use Xite\Xitekit\Core\Table\Table;

it('drops the keys and filter a run body names', function (): void {
    $run = RunRequest::fromJson(json_decode('{"fields":{"note":"x"},"background":false,"keys":[3,6],"filter":{"team_id":20}}'));
    expect((array) $run->fields)->toBe(['note' => 'x'])->and($run->inBackground())->toBeFalse()->and($run->state)->toBeNull()
        ->and(RunRequest::fromJson(json_decode('{"fields":{},"state":{"token":"short"}}'))->state)->toBe('')
        ->and(RunRequest::fromJson(json_decode('{"fields":{},"state":{"token":"abcdefghijklmnop"}}'))->state)->toBe('abcdefghijklmnop');
    foreach (['[]', '{}', '{"fields":[]}', '{"fields":{},"background":"no"}', '"x"'] as $body) {
        expect(fn () => RunRequest::fromJson(json_decode($body)))->toThrow(InvalidArgumentException::class);
    }
});

it('answers run ids, progress and channels in the schema shapes', function (): void {
    $id = RunId::of('run-1');
    expect(RunId::tryFrom('../etc'))->toBeNull()->and(RunId::tryFrom(''))->toBeNull()->and(RunId::tryFrom(str_repeat('a', 65)))->toBeNull()
        ->and($id->channel())->toBe('private-xk.run.run-1')
        ->and(json_encode(RunStarted::finished($id, RunProgress::of(1, 3, 2, true))))->toBe('{"runId":"run-1","progress":{"done":1,"total":3,"failed":2,"finished":true}}')
        ->and(json_encode(RunStarted::background($id)))->toBe('{"runId":"run-1"}')
        ->and(json_encode(RunProgress::of(1, 3, 2, true)))->toBe('{"done":1,"total":3,"failed":2,"finished":true}')
        ->and(RunProgress::of(0, 3, 3, true)->failed)->toBe(3)
        ->and(strlen(RunId::random()->value))->toBe(32)
        ->and(fn () => RunProgress::of(2, 3, 2, false))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RunProgress::of(-1, 3, 0, false))->toThrow(InvalidArgumentException::class);
});

it('offers a bulk action only when its gate passes', function (): void {
    $table = Table::make('items')->column(Column::text('name'))
        ->command(Command::bulk('archive', 'Archive')->icon('i-lucide-zap'), Command::bulk('purge', 'Purge')->icon('i-lucide-zap')->can('items.purge'), Command::rowAction('edit', 'Edit')->icon('i-lucide-zap'))
        ->authorize([]);
    expect($table->bulkAction('archive')?->key)->toBe('archive')
        ->and($table->bulkAction('purge'))->toBeNull()
        ->and($table->bulkAction('edit'))->toBeNull()
        ->and($table->hasBulkActions())->toBeTrue()
        ->and(Table::make('x')->column(Column::text('a'))->hasBulkActions())->toBeFalse();
});

it('reads a run id only from the exact private run channel name', function (): void {
    expect(RunId::fromChannel('private-xk.run.run-1')?->value)->toBe('run-1')
        ->and(RunId::of('run-1')->channel())->toBe('private-xk.run.run-1');
    foreach (['presence-xk.run.run-1', 'xk.run.run-1', 'private-xk.run.run-1.x', "private-xk.run.run-1\n", 'private-xk.run.', 'private-xk.runs.run-1', 'private-encrypted-xk.run.run-1'] as $name) {
        expect(RunId::fromChannel($name))->toBeNull();
    }
});
