<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

/** An action on one token or connection of a `profile.mcp` page (D242). */
enum McpItemAction: string
{
    case Level = 'level';
    case Revoke = 'revoke';
}
