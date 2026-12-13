<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** The value shape a filter sends. */
enum FilterState: string
{
    case Scalar = 'scalar';
    case List = 'list';
    case Range = 'range';
}
