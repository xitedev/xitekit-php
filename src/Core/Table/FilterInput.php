<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use Brick\Math\BigDecimal;
use Xite\Xitekit\Core\Number;

/**
 * A filter value as the query applied it, typed by the filter: see {@see FilterInputKind} for
 * what `$value` holds. `toValue()` gives the value `meta.filters` reports (D38).
 */
final readonly class FilterInput
{
    /**
     * @param  string|bool|int|BigDecimal|list<string|bool|int>|array{from?: string|BigDecimal, to?: string|BigDecimal}  $value
     */
    public function __construct(public FilterInputKind $kind, public string|bool|int|BigDecimal|array $value) {}

    /**
     * The value for `meta.filters` (`filter.schema.json#/$defs/value`): numbers as safe
     * integers or decimal strings, dates as `YYYY-MM-DD`.
     *
     * @return string|bool|int|list<string|bool|int>|array{from?: string|int, to?: string|int}
     */
    public function toValue(): string|bool|int|array
    {
        $figure = static fn (mixed $bound): string|int => $bound instanceof BigDecimal ? Number::figure($bound) : (is_int($bound) ? $bound : (string) (is_string($bound) ? $bound : ''));
        $value = $this->value;
        if ($value instanceof BigDecimal) {
            return Number::figure($value);
        }
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_values(array_filter($value, static fn (mixed $item): bool => is_string($item) || is_bool($item) || is_int($item)));
        }
        $range = [];
        foreach (['from', 'to'] as $end) {
            if (array_key_exists($end, $value)) {
                $range[$end] = $figure($value[$end]);
            }
        }

        return $range;
    }
}
