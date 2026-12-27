<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

enum DateStyle: string
{
    case Short = 'short';
    case Medium = 'medium';
    case Long = 'long';
    /** D252: two-digit day and month and a four-digit year, in the formatting locale's order. */
    case Numeric = 'numeric';
}
