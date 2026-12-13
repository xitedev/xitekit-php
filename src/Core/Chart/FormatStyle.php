<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Chart;

/** Number style of a `valueFormat`. */
enum FormatStyle: string
{
    case Number = 'number';

    case Percent = 'percent';

    case Money = 'money';
}
