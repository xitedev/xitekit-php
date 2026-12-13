<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Chart;

/** Bucket size of a time axis (`xUnit`), for label formatting only. */
enum XUnit: string
{
    case Hour = 'hour';

    case Day = 'day';

    case Week = 'week';

    case Month = 'month';

    case Quarter = 'quarter';

    case Year = 'year';
}
