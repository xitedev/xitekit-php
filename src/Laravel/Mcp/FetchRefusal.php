<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Xite\Xitekit\Core\Mcp\OAuth\DocumentRefusal;

/**
 * Why a client metadata document could not be fetched (D243 item 4): the authorize page answers
 * an error page, never a redirect. A refused document is a {@see DocumentRefusal}.
 */
enum FetchRefusal
{
    /** The host did not resolve, the connection or read failed or timed out, or the body grew past 16 KiB. */
    case Unreachable;
    /** The host resolves to an address that is not public unicast (SSRF guard). */
    case Address;
    /** An answer other than `200` (redirects are not followed). */
    case Status;
}
