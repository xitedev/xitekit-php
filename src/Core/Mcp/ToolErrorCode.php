<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

/** The stable codes of a tool call's error (D243 item 9). */
enum ToolErrorCode: string
{
    /** Not permitted, or an unknown tool (one answer for both). */
    case Forbidden = 'forbidden';
    /** No such record within the actor's reach. */
    case NotFound = 'not_found';
    /** Arguments that do not match. */
    case Invalid = 'invalid';
    /** A changed record, a reused idempotency key, a running call. */
    case Conflict = 'conflict';
    /** The action's own rules refuse it now. */
    case Blocked = 'blocked';
    /** Too many calls; retry after `retry_after` seconds. */
    case RateLimited = 'rate_limited';
    /** An apply of a destructive tool without `confirm`, `reason` or `confirm_token`. */
    case ConfirmRequired = 'confirm_required';
    /** A confirm token that is forged, for another call, expired or used. */
    case ConfirmInvalid = 'confirm_invalid';
    /** A service outside the application failed. */
    case UpstreamError = 'upstream_error';
    /** Anything else; the cause goes only to the log. */
    case Internal = 'internal';
}
