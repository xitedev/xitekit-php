<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Chart;

use Brick\Math\BigDecimal;

/** One bar of {@see ChartData::waterfall()} (D228): a change, or the running total so far. */
final readonly class WaterfallStep
{
    private function __construct(public string $label, public ?BigDecimal $change) {}

    /** A change, drawn from where the previous bar ended. */
    public static function change(string $label, BigDecimal|int|string $value): self
    {
        return new self($label, BigDecimal::of($value));
    }

    /** The running sum so far, drawn from zero. */
    public static function total(string $label): self
    {
        return new self($label, null);
    }
}
