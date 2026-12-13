<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** Numbered pages or previous / next only. */
enum PaginationMode: string
{
    case Numbered = 'numbered';
    case Simple = 'simple';
}
