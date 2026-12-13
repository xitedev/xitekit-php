<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Xite\Xitekit\Core\Access\Reached;
use Xite\Xitekit\Core\Access\Scope;
use Xite\Xitekit\Core\Access\Scopes;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Table\SelectedRows;

/**
 * Keys from the client, reached through the actor's {@see Scope} (`docs/security.md`). A key
 * outside the scope answers exactly as a key that does not exist: a `404` with the shared
 * not-found body. The handler gets a {@see Reached} record, never the raw key.
 */
final class Records
{
    private function __construct() {}

    /**
     * The record `$key` names; `404` outside the scope.
     *
     * @template T
     *
     * @param  Scope<T>  $scope
     * @return Reached<T>
     *
     * @throws NotFoundHttpException
     */
    public static function reach(Scope $scope, Key $key): Reached
    {
        return Scopes::reach($scope, $key) ?? throw new NotFoundHttpException;
    }

    /**
     * The record a route parameter names (`/items/{item}`: `reachParam($request, 'item', $scope)`),
     * read as {@see Key::fromUrl()}. A value that breaks the key rule and a record outside the
     * scope are both `404`; a route without the parameter is a mistake (a `LogicException`, not
     * a silent `404`). Use no implicit model binding on such a route: it would load the record
     * before the scope.
     *
     * @template T
     *
     * @param  Scope<T>  $scope
     * @return Reached<T>
     *
     * @throws NotFoundHttpException
     */
    public static function reachParam(Request $request, string $name, Scope $scope): Reached
    {
        $route = $request->route();
        if ($route === null || ! array_key_exists($name, $route->parameters())) {
            throw new LogicException("the route has no parameter `{$name}`");
        }
        $value = $route->parameter($name);
        $key = is_string($value) ? Key::fromUrl($value) : null;

        return self::reach($scope, $key ?? throw new NotFoundHttpException);
    }

    /**
     * Every record `$keys` name, in order; one key outside the scope is `404` for the whole
     * call (a reorder, D52).
     *
     * @template T
     *
     * @param  Scope<T>  $scope
     * @param  list<Key>  $keys
     * @return list<Reached<T>>
     *
     * @throws NotFoundHttpException
     */
    public static function reachAll(Scope $scope, array $keys): array
    {
        $all = [];
        foreach (Scopes::reachEach($scope, $keys) as $reached) {
            $all[] = $reached ?? throw new NotFoundHttpException;
        }

        return $all;
    }

    /**
     * The records of `$keys` the scope reaches, in order; keys outside it are dropped, never an
     * error and never counted (a selection, the rows of a bulk run: a row the actor no longer
     * reaches is gone, never `failed`, which would say it exists).
     *
     * @template T
     *
     * @param  Scope<T>  $scope
     * @param  list<Key>  $keys
     * @return list<Reached<T>>
     */
    public static function reachPresent(Scope $scope, array $keys): array
    {
        return array_values(array_filter(Scopes::reachEach($scope, $keys), static fn (?Reached $reached): bool => $reached !== null));
    }

    /**
     * The rows a bulk run acts on: the stored selection of this table and actor, reached again
     * (never keys from the run request). Keys picked one by one: the stored keys. "Select all":
     * `$candidates` are the keys of every row under the current filters from the app's query,
     * less the rows taken out of the selection; the scope checks them again.
     *
     * @template T
     *
     * @param  Scope<T>  $scope
     * @param  list<Key>  $candidates
     * @return list<Reached<T>>
     */
    public static function reachSelected(Scope $scope, SelectedRows $selection, array $candidates): array
    {
        if (! $selection->all) {
            return self::reachPresent($scope, array_map(Key::of(...), $selection->keys));
        }

        return self::reachPresent($scope, array_values(array_filter($candidates, static fn (Key $key): bool => $selection->isSelected($key))));
    }
}
