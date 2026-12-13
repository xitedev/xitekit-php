<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** A filter `type`. */
enum FilterType: string
{
    case Text = 'text';
    case Number = 'number';
    case Boolean = 'boolean';
    case Select = 'select';
    case AsyncSelect = 'async_select';
    case Date = 'date';
    case DateRange = 'date_range';
    case NumberRange = 'number_range';
}
