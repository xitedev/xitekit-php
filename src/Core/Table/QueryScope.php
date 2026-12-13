<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use Xite\Xitekit\Core\Validate;

/**
 * What a query may apply for the current actor: never a key of a hidden or masked column.
 *
 * @internal built by {@see Table::queryScope()}
 */
final readonly class QueryScope
{
    /**
     * @param  array<string, string>  $labels  title by visible column name
     * @param  array<string, true>  $columnKeys  every key of a visible column
     * @param  array<string, true>  $masked  every key of a visible masked column
     * @param  array<string, true>  $unusable  keys of hidden or masked columns
     * @param  list<Filter>  $filters  filters that may be applied, in table order, each name once
     * @param  list<string>  $sortAllowed
     * @param  list<string>|null  $search  `search[key]` keys; null when search is off
     * @param  list<string>  $includes  relations offered to `include=` (D120)
     */
    public function __construct(
        public array $labels,
        public array $columnKeys,
        public array $masked,
        public array $unusable,
        public array $filters,
        public array $sortAllowed,
        public ?string $sortDefault,
        public ?array $search,
        public bool $strictToggle,
        public array $includes,
    ) {}

    /** Whether the server may sort by `$expression`: every key allowed, or not a hidden or masked column's. */
    public function sortUsable(string $expression): bool
    {
        if (! Validate::sortExpression($expression)) {
            return false;
        }
        foreach (explode(',', $expression) as $part) {
            $key = ltrim($part, '-');
            if (! in_array($key, $this->sortAllowed, true) && isset($this->unusable[$key])) {
                return false;
            }
        }

        return true;
    }

    /** Why a key that is not applied is dropped (Q13). */
    public function reason(string $key): IgnoreReason
    {
        return match (true) {
            isset($this->masked[$key]) => IgnoreReason::Masked,
            isset($this->columnKeys[$key]) => IgnoreReason::NotAllowed,
            default => IgnoreReason::Unknown,
        };
    }
}
