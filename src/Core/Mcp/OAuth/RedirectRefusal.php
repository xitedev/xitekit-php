<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

/** Why a redirect URI is refused. */
enum RedirectRefusal
{
    /** Not an absolute URL, or white space or control characters. */
    case Malformed;
    /** A fragment, userinfo, or a scheme other than `https` and loopback `http`. */
    case Forbidden;
    /** An `https` URI on an IP literal, a reserved or single-label name, or a non-default port. */
    case NotPublic;
}
