<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

/** Why a client metadata document is refused. */
enum DocumentRefusal
{
    case TooLarge;
    case NotObject;
    /** `client_id` is not the document URL byte for byte. */
    case IdMismatch;
    /** No usable `client_name`. */
    case Name;
    /** `redirect_uris` missing, empty, too many, or one breaks the rules. */
    case RedirectUris;
    /** `token_endpoint_auth_method` other than `none` (a CIMD client is public). */
    case AuthMethod;
    /** `grant_types` or `response_types` outside ours. */
    case Types;
}
