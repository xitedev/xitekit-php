<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

/** What {@see McpApp::notify()} tells the actor about. */
enum McpEventKind: string
{
    /** A personal token was created. */
    case TokenCreated = 'token_created';
    /** A personal token's level was raised (its secret rotated). */
    case TokenRaised = 'token_raised';
    /** An app was connected over OAuth: its first code was exchanged. */
    case Connected = 'connected';
    /** A connection's level was raised. */
    case ConnectionRaised = 'connection_raised';
    /** A connection was ended by a security rule: `code_replay`, `refresh_reuse` or `refresh_foreign_client`. */
    case ConnectionEnded = 'connection_ended';
}
