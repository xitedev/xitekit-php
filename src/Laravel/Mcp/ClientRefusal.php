<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

/** Why a pre-registered client was refused. */
enum ClientRefusal
{
    /** A name that is empty once sanitised, or longer than 100 characters. */
    case BadName;
    /** No redirect URI, more than {@see McpClients::MAX_REDIRECT_URIS}, or one the redirect rules refuse. */
    case BadRedirect;
}
