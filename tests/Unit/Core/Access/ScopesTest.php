<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Access\Reached;
use Xite\Xitekit\Core\Access\Scope;
use Xite\Xitekit\Core\Access\Scopes;
use Xite\Xitekit\Core\Key;

/** @return Scope<string> */
function teamScope(array $rows): Scope
{
    return new class($rows) implements Scope
    {
        public int $calls = 0;

        /** @param array<int|string, string> $rows */
        public function __construct(private array $rows) {}

        public function reach(Key $key): mixed
        {
            return $this->rows[$key->value] ?? null;
        }

        public function reachMany(array $keys): iterable
        {
            $this->calls++;
            // Database order, a key not asked for, and one row per key.
            $found = [[Key::of(99), 'stray']];
            $seen = [];
            foreach (array_reverse($keys) as $key) {
                if (isset($this->rows[$key->value]) && is_int($key->value) && ! in_array($key->value, $seen, true)) {
                    $seen[] = $key->value;
                    $found[] = [$key, $this->rows[$key->value]];
                }
            }

            return $found;
        }
    };
}

it('reaches a key in scope and nothing outside it', function (): void {
    $scope = teamScope([1 => 'A-1']);
    expect(Scopes::reach($scope, Key::of(1)))->toBeInstanceOf(Reached::class)
        ->and(Scopes::reach($scope, Key::of(1))->record)->toBe('A-1')
        ->and(Scopes::reach($scope, Key::of(2)))->toBeNull();
});

it('pairs records with keys by key, never by position, once per occurrence', function (): void {
    $scope = teamScope([1 => 'A-1', 3 => 'A-3']);
    $reached = Scopes::reachEach($scope, [Key::of(1), Key::of(2), Key::of(3), Key::of('1'), Key::of(1)]);
    expect(array_map(fn (?Reached $row) => $row?->record, $reached))->toBe(['A-1', null, 'A-3', null, null])
        ->and($scope->calls)->toBe(1)
        ->and(Scopes::reachEach($scope, []))->toBe([])
        ->and($scope->calls)->toBe(1);
});
