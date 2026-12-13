<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Access;

use Xite\Xitekit\Core\Key;

/** Asks a {@see Scope} for the records client keys name. */
final class Scopes
{
    private function __construct() {}

    /**
     * The record `$key` names, null outside the scope.
     *
     * @template T
     *
     * @param  Scope<T>  $scope
     * @return Reached<T>|null
     */
    public static function reach(Scope $scope, Key $key): ?Reached
    {
        $record = $scope->reach($key);

        return $record === null ? null : Reached::by($key, $record);
    }

    /**
     * One entry per key of `$keys`, in order, null outside the scope, from one
     * {@see Scope::reachMany()} call (none for an empty list). Records are paired with keys by
     * key, never by position, and each record answers one occurrence of its key.
     *
     * @template T
     *
     * @param  Scope<T>  $scope
     * @param  list<Key>  $keys
     * @return list<Reached<T>|null>
     */
    public static function reachEach(Scope $scope, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        /** @var list<array{Key, T}|null> $found */
        $found = [];
        foreach ($scope->reachMany($keys) as $entry) {
            $found[] = $entry;
        }
        $reached = [];
        foreach ($keys as $key) {
            $slot = null;
            foreach ($found as $index => $entry) {
                if ($entry !== null && self::same($entry[0], $key)) {
                    $slot = $index;
                    break;
                }
            }
            if ($slot === null) {
                $reached[] = null;

                continue;
            }
            $entry = $found[$slot];
            $found[$slot] = null;
            $reached[] = $entry === null || $entry[1] === null ? null : Reached::by($key, $entry[1]);
        }

        return $reached;
    }

    /** The same key: an integer and its decimal string are different keys. */
    private static function same(Key $a, Key $b): bool
    {
        return $a->value === $b->value;
    }
}
