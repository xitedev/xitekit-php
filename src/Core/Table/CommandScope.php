<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** Where a command sits: the toolbar, a row, or the bulk actions. */
enum CommandScope: string
{
    case Global = 'global';
    case Row = 'row';
    case Bulk = 'bulk';
}
