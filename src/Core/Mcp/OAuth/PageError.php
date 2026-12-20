<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

/**
 * Why an authorization request is refused before its redirect URI is trusted: answered with an
 * error page (`400`), never a redirect (D243 item 3). A redirect URI that breaks the profile is refused with its
 * {@see RedirectRefusal} instead.
 */
enum PageError
{
    /** The query is too large or repeats a parameter. */
    case Malformed;
    /** No `client_id`, or one too long. */
    case Client;
    /** No `redirect_uri`, or one too long. */
    case MissingRedirect;
    /** The client is unknown or disabled. */
    case UnknownClient;
    /** The redirect URI is not one the client registered. */
    case UnregisteredRedirect;
}
