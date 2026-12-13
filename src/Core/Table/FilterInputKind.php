<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** The shape of an applied filter value. */
enum FilterInputKind
{
    /** A trimmed string of at most 255 characters without control characters. */
    case Text;
    /** A `Brick\Math\BigDecimal`. */
    case Number;
    /** `true` or `false` (a boolean filter without options). */
    case Bool;
    /** A `YYYY-MM-DD` string of a real calendar day, year 1 to 9999. */
    case Date;
    /** One option value (string, safe integer or boolean), or an async select's key string. */
    case Choice;
    /** A list of option values, each once, in query order. */
    case Choices;
    /** `{from?: BigDecimal, to?: BigDecimal}`. */
    case NumberRange;
    /** `{from?: string, to?: string}` of dates. */
    case DateRange;
    /** `{from?: string, to?: string}` of trimmed text. */
    case TextRange;
}
