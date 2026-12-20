<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Illuminate\Contracts\Auth\Authenticatable;
use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Auth\McpMaxLevel;
use Xite\Xitekit\Core\Mcp\Caller;
use Xite\Xitekit\Core\Mcp\Guards;
use Xite\Xitekit\Core\Mcp\Principal;

/** Who calls, as authenticated for one MCP request. */
final readonly class McpSession
{
    /** @param array<string, true> $permissions */
    public function __construct(
        public Authenticatable $user,
        public Principal $principal,
        public McpLevel $token,
        public McpMaxLevel $cap,
        private array $permissions,
        public string $requestId,
    ) {}

    public function caller(Guards $guards): Caller
    {
        return new Caller($this->principal, $this->token, $this->cap, fn (string $permission): bool => isset($this->permissions[$permission]), $guards);
    }
}
