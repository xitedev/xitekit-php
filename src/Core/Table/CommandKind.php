<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** What a command does. */
enum CommandKind: string
{
    case Link = 'link';
    case Modal = 'modal';
    case Action = 'action';
}
