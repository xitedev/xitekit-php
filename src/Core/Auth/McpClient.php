<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use InvalidArgumentException;

/**
 * An AI agent (an OAuth client) as the actor sees it (`form.schema.json#/$defs/mcpClient`):
 * its sanitised, self-asserted name, the host of its client metadata document URL (or for a
 * registered client the host of its redirect URI, never a self-asserted `client_uri`) and
 * whether it is verified (D243 item 4; never with a loopback redirect).
 */
final readonly class McpClient
{
    private function __construct(public string $name, public string $clientHost, public bool $verified) {}

    public static function of(string $name, string $clientHost, bool $verified = false): self
    {
        if (! Mcp::isClientName($name)) {
            throw new InvalidArgumentException('`client.name` is 1 to '.Mcp::MAX_CLIENT_NAME.' characters without control or bidirectional characters (D241)');
        }
        if (! Mcp::isMcpHost($clientHost)) {
            throw new InvalidArgumentException('`client.clientHost` `'.addcslashes($clientHost, "\0..\37").'` is not a lowercase host name or loopback address (D241)');
        }

        return new self($name, $clientHost, $verified);
    }

    /** @return array{name: string, clientHost: string, verified: bool} */
    public function toArray(): array
    {
        return ['name' => $this->name, 'clientHost' => $this->clientHost, 'verified' => $this->verified];
    }
}
