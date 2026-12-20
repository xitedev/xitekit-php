<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

/** What {@see Guards::reserve()} found for an idempotency key. */
enum ReservedKind
{
    /** Reserved for this call: run the tool. */
    case Fresh;
    /** The stored answer of the same call: replay it. */
    case Replay;
    /** The stored error of the same call, which may have written before it failed. */
    case ReplayError;
    /** The key is reserved by a call still running, or one whose outcome is unknown. */
    case Running;
    /** The key was used with other arguments or by another tool. */
    case Mismatch;
}
