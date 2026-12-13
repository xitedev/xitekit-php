<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Access;

use Xite\Xitekit\Core\Key;

/**
 * The records one actor may reach in one resource, implemented once per resource and built per
 * request from the actor (its tenant, team or ownership).
 *
 * Every key that comes from the client (a modal load, a live validation, a row button, a
 * reveal, a reorder, a selection, a route parameter) names a record the actor may not own, so
 * handlers ask the scope ({@see Scopes}) and get a {@see Reached} record, never the raw key. A
 * key outside the scope gets the answer of a key that does not exist (`404` with the shared
 * not-found body): nothing tells the two apart.
 *
 * {@see reach()} answers null both for a key that names no record and for a record the actor
 * may not see. Scope by the actor in the query itself (`WHERE id = ? AND team_id = ?`), not by
 * loading the record and comparing afterwards. A JSON body may send an integer key as a string
 * (`"1"`): over an integer key column read a string key through {@see Key::fromUrl()}, so only
 * the canonical decimal names the row (D102); over a text key column, match the exact string.
 *
 * @template TRecord
 */
interface Scope
{
    /**
     * The record `$key` names, when the actor may reach it.
     *
     * @return TRecord|null
     */
    public function reach(Key $key): mixed;

    /**
     * The records of `$keys` the actor may reach, each with the key it answers, in any order;
     * keys outside the scope are left out. Never called with an empty list. A returned key that
     * was not asked for is ignored, and each returned record answers one occurrence of its key.
     * Implement it with one query (`WHERE id IN (..) AND team_id = ?`), or by calling
     * {@see reach()} per key.
     *
     * @param  non-empty-list<Key>  $keys
     * @return iterable<array{Key, TRecord}>
     */
    public function reachMany(array $keys): iterable;
}
