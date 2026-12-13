<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Detail;

/** Which way a flow block is laid out. */
enum FlowDirection: string
{
    case Right = 'right';
    case Down = 'down';
}
