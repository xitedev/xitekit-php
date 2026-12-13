<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Detail;

/** How a flow node or edge changed against the record's previous state (D228). */
enum FlowState: string
{
    case Normal = 'normal';
    case Changed = 'changed';
    case Added = 'added';
    case Removed = 'removed';
}
