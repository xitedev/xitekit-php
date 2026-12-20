<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use InvalidArgumentException;

/**
 * The answer of a `profile.mcp` action (`auth.schema.json#/$defs/mcpResponse`, D242), sent
 * only as plain JSON with `Cache-Control: no-store`: `created` carries the new token and its
 * secret, shown once (a creation, or a raise that rotated the secret); `token` and `connection`
 * answer a level change; `revoked` answers a revoke. `print_r`/`var_dump` never show the
 * secret, and the answer refuses `serialize()`.
 */
final class McpResponse
{
    /** @param array<string, mixed> $wire */
    private function __construct(private readonly array $wire) {}

    public static function created(McpToken $token, #[\SensitiveParameter] string $secret): self
    {
        if (! Mcp::isTokenSecret($secret) || ! str_starts_with($secret, $token->prefix())) {
            throw new InvalidArgumentException('mcpResponse: `secret` is `xkmcp_pat_` and 43 to 118 base64url characters, starting with its token\'s prefix (D242)');
        }

        return new self(['token' => self::checked($token), 'secret' => $secret]);
    }

    public static function token(McpToken $token): self
    {
        return new self(['token' => self::checked($token)]);
    }

    public static function connection(McpConnection $connection): self
    {
        $problem = $connection->problem();
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }

        return new self(['connection' => $connection->toArray()]);
    }

    public static function revoked(): self
    {
        return new self(['status' => 'revoked']);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->wire;
    }

    public function __serialize(): array
    {
        throw new \LogicException('an MCP answer may carry a secret shown once and is never serialized');
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['answer' => implode(',', array_keys($this->wire)).(isset($this->wire['secret']) ? ' [secret redacted]' : '')];
    }

    /** @return array<string, mixed> */
    private static function checked(McpToken $token): array
    {
        $problem = $token->problem();
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }

        return $token->toArray();
    }
}
