<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** How the server applies a filter. */
enum FilterStrategy: string
{
    case Exact = 'exact';
    case Prefix = 'prefix';
    case In = 'in';
    case Range = 'range';
    case Custom = 'custom';
}
