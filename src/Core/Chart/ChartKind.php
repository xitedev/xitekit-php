<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Chart;

/** The chart kinds (`$defs/chartKind`): D78's ten and `waterfall` (D228). */
enum ChartKind: string
{
    case Line = 'line';

    case Area = 'area';

    case Bar = 'bar';

    case BarHorizontal = 'bar_horizontal';

    case Radar = 'radar';

    case Pie = 'pie';

    case Donut = 'donut';

    case Funnel = 'funnel';

    case Scatter = 'scatter';

    case Gauge = 'gauge';

    case Waterfall = 'waterfall';

    /** Series of values against labels. */
    public function isCategory(): bool
    {
        return in_array($this, [self::Line, self::Area, self::Bar, self::BarHorizontal, self::Radar], true);
    }

    /** One series of non-negative values against labels. */
    public function isPartOfWhole(): bool
    {
        return in_array($this, [self::Pie, self::Donut, self::Funnel], true);
    }

    public function stackable(): bool
    {
        return in_array($this, [self::Line, self::Area, self::Bar, self::BarHorizontal], true);
    }

    public function hasAxisTitles(): bool
    {
        return in_array($this, [self::Line, self::Area, self::Bar, self::BarHorizontal, self::Scatter, self::Waterfall], true);
    }
}
