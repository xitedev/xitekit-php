<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

/** Whether search engines may index the page (`head.robots`). */
enum Robots: string
{
    case Noindex = 'noindex';
    case Index = 'index';
}
