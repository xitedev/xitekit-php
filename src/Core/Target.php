<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

/** Where a link opens. */
enum Target: string
{
    case Self = '_self';
    case Blank = '_blank';
}
