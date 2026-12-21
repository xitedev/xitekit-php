<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\ChangeLog;

/**
 * Where a change came from (D249 item 5), in the spec's order. The server sets it; no request
 * ever does.
 */
enum Origin: string
{
    /** The backend's page routes and `/_xk/` calls. */
    case Ui = 'ui';
    /** Routes the application marks as its API. */
    case Api = 'api';
    /** The backend's MCP server. */
    case Mcp = 'mcp';
    case Console = 'console';
    /** A queued job that carries no origin of its dispatcher. */
    case Queue = 'queue';
    /** None of the others. */
    case System = 'system';
}
