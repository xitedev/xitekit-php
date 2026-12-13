<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** One filter value the query could not apply: a 422 (D48 on an Inertia visit). */
final readonly class InvalidFilter
{
    /**
     * @param  string  $key  the error key: `filter.{name}`, `filter.{name}.from` or `.to`
     * @param  string  $label  the filter title, else its column's title, else its name
     */
    public function __construct(public string $key, public string $filter, public string $label) {}

    public function message(): string
    {
        return "{$this->label}: invalid value.";
    }
}
