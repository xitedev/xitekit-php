<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Search;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableQuery;
use Xite\Xitekit\Laravel\EngineSearch;
use Xite\Xitekit\Laravel\RankedKeys;

function engineTable(bool $engine = true): Table
{
    $search = Search::fields('name')->minLength(2);

    return Table::make('items')
        ->column(Column::text('id')->sortable())
        ->column(Column::text('name')->searchable())
        ->search($engine ? $search->engine() : $search)
        ->sort('id', 'id')
        ->authorize([]);
}

it('reads the term only when it applies, and refuses an SQL table', function (): void {
    $table = engineTable();
    expect(EngineSearch::term($table, TableQuery::parse($table, 'search=widget')))->toBe('widget')
        ->and(EngineSearch::term($table, TableQuery::parse($table, 'search=w')))->toBeNull()
        ->and(EngineSearch::term($table, TableQuery::parse($table, '')))->toBeNull()
        ->and(fn () => EngineSearch::term(engineTable(false), TableQuery::parse(engineTable(false), 'search=widget')))->toThrow(LogicException::class, 'has no engine search');
});

it('keeps only re-checked keys in rank order, paging the engine until the cap', function (): void {
    $asked = [];
    // The engine ranks 1..100 best first; the re-check lets through every third key.
    $engine = function (int $limit) use (&$asked): array {
        $asked[] = $limit;

        return array_slice(range(100, 1), 0, $limit);
    };
    $recheck = static fn (array $keys): array => array_values(array_filter($keys, static fn (int|string $key): bool => (int) $key % 3 === 0));
    $ranked = EngineSearch::rank($engine, $recheck, 10);
    expect($ranked->keys())->toBe([99, 96, 93, 90, 87, 84, 81, 78, 75, 72])
        ->and($ranked->total())->toBe(10)
        // 20 candidates hold only 6 that pass: the window grows to 80, and the cap stops it.
        ->and($asked)->toBe([20, 80]);

    $asked = [];
    $all = EngineSearch::rank($engine, $recheck, 50);
    // 33 keys pass in all; the window grows 100 → 400, where the engine runs dry.
    expect($all->total())->toBe(33)
        ->and($asked)->toBe([100, 400]);
});

it('grows the window while the engine fills it', function (): void {
    $asked = [];
    $engine = function (int $limit) use (&$asked): array {
        $asked[] = $limit;

        return range(1, $limit);
    };
    // Nothing passes: the window grows to its maximum, then the search ends.
    $ranked = EngineSearch::rank($engine, static fn (array $keys): array => [], 1000);
    expect($ranked->isEmpty())->toBeTrue()
        ->and($asked)->toBe([2000, 8000, 10000]);
});

it('drops keys the re-check does not return, whatever it adds', function (): void {
    $ranked = EngineSearch::rank(static fn (int $limit): array => [5, 7, 5], static fn (array $keys): array => ['7', 42]);
    expect($ranked->keys())->toBe([7])
        ->and(fn () => EngineSearch::rank(static fn (int $limit): array => [null], static fn (array $keys): array => $keys))->toThrow(LogicException::class, 'the engine')
        ->and(fn () => EngineSearch::rank(static fn (int $limit): array => [1], static fn (array $keys): array => [1.5]))->toThrow(LogicException::class, 'the re-check')
        ->and(EngineSearch::rank(static fn (int $limit): array => [1], static fn (array $keys): array => $keys, 0)->isEmpty())->toBeTrue();
});

it('orders rows by rank and pages the ranked keys', function (): void {
    $ranked = new RankedKeys([3, 1, 2]);
    $rows = [['id' => 1], ['id' => '2'], ['id' => 3], ['id' => 4], ['id' => 1]];
    expect($ranked->inRankOrder($rows, static fn (array $row): int|string => $row['id']))->toBe([['id' => 3], ['id' => 1], ['id' => '2']])
        ->and($ranked->page(1, 2))->toBe([3, 1])
        ->and($ranked->page(2, 2))->toBe([2])
        ->and($ranked->page(3, 2))->toBe([])
        ->and($ranked->has('3'))->toBeTrue()
        ->and($ranked->has(4))->toBeFalse();
});
