<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** The search mode. */
enum SearchMode: string
{
    case Hybrid = 'hybrid';
    case Exact = 'exact';
    case Strict = 'strict';
}
