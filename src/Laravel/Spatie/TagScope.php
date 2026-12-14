<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Spatie;

use Illuminate\Database\Eloquent\Model;
use Xite\Xitekit\Core\Access\Reached;

/**
 * Which existing tags {@see TagsField::suggestions()} may offer an actor.
 *
 * Suggestions are only one way a tag namespace shows what it holds: {@see TagsField::save()}
 * matches a typed name or slug against every tag of the namespace, and {@see TagsField::value()}
 * then shows the stored spelling. A namespace several tenants write into is therefore an oracle
 * even without suggestions: give each tenant its own namespace (`ofType("tenant-7:topics")`).
 */
final readonly class TagScope
{
    /** @param list<Model>|null $records */
    private function __construct(public bool $namespace, public ?array $records) {}

    /** No suggestions: the safe default. */
    public static function none(): self
    {
        return new self(false, null);
    }

    /**
     * Every tag of the namespace: only for a namespace the actor may read whole, such as a
     * vocabulary the application curates for everyone, or one namespace per tenant.
     */
    public static function wholeNamespace(): self
    {
        return new self(true, null);
    }

    /**
     * The namespace's tags attached to these records, each reached through the actor's scope.
     * One query per record: pass a bounded list.
     *
     * @param  Reached<Model>  ...$records
     */
    public static function attachedTo(Reached ...$records): self
    {
        return new self(false, array_values(array_map(static fn (Reached $record): Model => $record->record, $records)));
    }
}
