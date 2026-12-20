<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

/** The tables of the package's MCP migration. */
final class McpTables
{
    /** Personal tokens and OAuth access and refresh tokens: only the SHA-256 of a secret. */
    public const string TOKENS = 'xk_mcp_tokens';

    /** Reserved idempotency keys of write tools and their outcomes, 24 hours. */
    public const string IDEMPOTENCY = 'xk_mcp_idempotency';

    /** OAuth clients: client ID metadata documents and pre-registered clients. */
    public const string CLIENTS = 'xk_mcp_clients';

    /** OAuth grants: one consent each, the family of its access and refresh tokens. */
    public const string GRANTS = 'xk_mcp_grants';

    /** Authorization codes, 60 seconds, single use. */
    public const string CODES = 'xk_mcp_codes';

    /** Checked authorization requests waiting for the actor's decision, 10 minutes. */
    public const string REQUESTS = 'xk_mcp_requests';

    private function __construct() {}
}
