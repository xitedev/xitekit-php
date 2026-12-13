<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** How a search key matches. */
enum SearchStrategy: string
{
    case Like = 'like';
    case Prefix = 'prefix';
    case FullText = 'full_text';
}
