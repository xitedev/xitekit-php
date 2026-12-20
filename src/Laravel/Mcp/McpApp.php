<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Illuminate\Contracts\Auth\Authenticatable;
use Xite\Xitekit\Core\Auth\LevelDays;
use Xite\Xitekit\Core\Auth\McpMaxLevel;
use Xite\Xitekit\Core\Mcp\Principal;
use Xite\Xitekit\Core\Mcp\Registry;

/**
 * The hooks an application gives its MCP server. Extend {@see McpAppDefaults} for the optional
 * ones; the hooks without a default are the checks a forgotten default would open.
 */
interface McpApp
{
    /** The application's tools. */
    public function registry(): Registry;

    /** The server's name, version and instructions. */
    public function info(): McpInfo;

    /** The application's name for its user model, stored with every token (`admin`): 1 to 64 characters. */
    public function userType(): string;

    /**
     * The actor with `$id` (as {@see Owner} stores it) when it may use MCP now: active, not
     * blocked, not deleted. A null only refuses the request: blocking or deleting an actor must
     * also call {@see McpTokens::revokeAll()}, or the tokens work again once it is let back in.
     */
    public function user(string $id): ?Authenticatable;

    /** The highest level the actor may hold now (D243 item 2); none ends every MCP access. */
    public function maxLevel(Authenticatable $user): McpMaxLevel;

    /** @return iterable<string> the permissions the actor holds now, as the tools name them */
    public function permissions(Authenticatable $user): iterable;

    /** The context a tool of `$user` runs with. */
    public function context(Authenticatable $user, Principal $principal, string $requestId): mixed;

    /** The MCP endpoint agents connect to: absolute `https`, no query or fragment, from configuration (never from `Host`). */
    public function mcpUrl(): string;

    /** The authorization server's issuer (RFC 8414): absolute `https`, from configuration. */
    public function issuer(): string;

    /**
     * The addresses of `$host`, for fetching a client metadata document. Every address must be
     * public unicast or the fetch is refused, whatever this returns.
     *
     * @return list<string>
     */
    public function resolve(string $host): array;

    /** OAuth grant ceilings by level ({@see McpGrants::defaultCeilingDays()}). */
    public function grantDays(): LevelDays;

    /** OAuth refresh token lives by level ({@see McpGrants::defaultRefreshDays()}), sliding, never past the grant's ceiling. */
    public function refreshDays(): LevelDays;

    /** Tells the actor about `$event`; a throwable is logged and the action stands. */
    public function notify(Authenticatable $user, McpEvent $event): void;

    /** Records an OAuth security event; a throwable is logged and the action stands. */
    public function oauthAudit(OAuthAudit $entry): void;

    /** The call budget. */
    public function budget(): Budget;

    /** Records `$entry`; a throwable fails the call as `internal`. */
    public function audit(Authenticatable $user, CallAudit $entry): void;
}
