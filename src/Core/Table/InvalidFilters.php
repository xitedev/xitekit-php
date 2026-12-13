<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use Closure;
use RuntimeException;

/**
 * Filter values a query could not apply. A plain-JSON client gets a 422 with
 * {@see errors()}; an Inertia visit gets the page of {@see $query} (the bad filters dropped,
 * their defaults not back) with {@see TableQuery::pageErrors()} (D48).
 */
final class InvalidFilters extends RuntimeException
{
    /** @param list<InvalidFilter> $errors */
    public function __construct(public readonly array $errors, public readonly TableQuery $query)
    {
        parent::__construct('invalid filter values: '.implode(' ', array_map(static fn (InvalidFilter $error): string => $error->key, $errors)));
    }

    /**
     * The `errors` of a validation-error body: each key with one message.
     *
     * @param  (Closure(InvalidFilter): string)|null  $message  defaults to `{label}: invalid value.`
     * @return array<string, list<string>>
     */
    public function errors(?Closure $message = null): array
    {
        $errors = [];
        foreach ($this->errors as $error) {
            $errors[$error->key] = [$message === null ? $error->message() : $message($error)];
        }

        return $errors;
    }
}
