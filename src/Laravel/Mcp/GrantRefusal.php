<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

/** Why a grant was not issued or changed. */
enum GrantRefusal
{
    /** The actor holds the most grants already. */
    case TooMany;
    /** The client is disabled. */
    case Disabled;
    /** The level's ceiling is zero days, or the grant would end at once. */
    case BadDays;
    /** The redirect URI is not registered, the challenge is malformed or the resource is not canonical. */
    case BadRequest;
    /** No live grant of the actor with that id. */
    case NotFound;
    /** The grant changed since the level was decided on. */
    case Changed;
}
