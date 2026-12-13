<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Chart;

/** The category axis of a category chart (`xType`). */
enum XType: string
{
    case Category = 'category';

    case Date = 'date';

    case Datetime = 'datetime';
}
