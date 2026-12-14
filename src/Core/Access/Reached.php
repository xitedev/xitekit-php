<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Access;

use Xite\Xitekit\Core\Key;

/**
 * A record the client named by key and the actor's {@see Scope} reached. Only {@see Scopes}
 * builds one, so a handler holding a `Reached` holds a record that went through a scope;
 * helpers that act on a record take one instead of a bare key. A guard by convention, not a
 * proof: a scope that reaches everything still type-checks. Keep scopes in one place per
 * resource and review them like the queries they are.
 *
 * @template-covariant TRecord
 */
final readonly class Reached
{
    /** @param TRecord $record */
    private function __construct(public Key $key, public mixed $record) {}

    /**
     * @internal built by {@see Scopes} only
     *
     * @template T
     *
     * @param  T  $record
     * @return self<T>
     */
    public static function by(Key $key, mixed $record): self
    {
        return new self($key, $record);
    }

    /**
     * The same reached key with a record derived from this one (its Eloquent model, a media
     * owner). Derive only from the reached record, never from the request: what it leads to
     * counts as reached through the scope.
     *
     * @template T
     *
     * @param  callable(TRecord): T  $derive
     * @return self<T>
     */
    public function map(callable $derive): self
    {
        return new self($this->key, $derive($this->record));
    }
}
