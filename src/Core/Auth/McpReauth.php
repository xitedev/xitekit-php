<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

/** `mcp.reauth` (D242): how create and a raise re-authenticate. */
enum McpReauth: string
{
    /** A `code` field (an actor with two-factor). */
    case Code = 'code';
    /** A current-password input. */
    case Password = 'password';
    /** A primary sign-in within the last 5 minutes; no field. */
    case Signin = 'signin';
}
