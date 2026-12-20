<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

/** What a principal is: an OAuth grant (all its tokens share it) or a personal token. */
enum PrincipalKind: string
{
    case Grant = 'grant';
    case Personal = 'pat';
}
