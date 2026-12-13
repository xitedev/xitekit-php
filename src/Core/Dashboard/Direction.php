<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Dashboard;

/** Direction of a stat change; the magnitude is never negative. */
enum Direction: string
{
    case Up = 'up';
    case Down = 'down';
    case Flat = 'flat';
}
