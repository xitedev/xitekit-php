<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** How a badge or a relation chip is drawn (D90). */
enum BadgeVariant: string
{
    case Soft = 'soft';
    case Solid = 'solid';
    case Outline = 'outline';
    case Subtle = 'subtle';
    case Dot = 'dot';
}
