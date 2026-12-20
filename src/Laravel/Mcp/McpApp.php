<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Xite\Xitekit\Core\Auth\LevelDays;
use Xite\Xitekit\Core\Auth\McpLimits;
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

    /**
     * Whether `$user` is an actor of {@see userType()}, such as `$user instanceof Admin`: owners
     * are matched by id alone, so in an application with several user models a customer must
     * never stand for the admin with the same id. No default.
     */
    public function owns(Authenticatable $user): bool;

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

    /**
     * Whether the session of `$request` is impersonated: the authorization endpoint, the consent
     * page and its decision (and the profile's MCP actions) answer `403` then (D243 item 7). No
     * default: an application that impersonates must say so.
     */
    public function impersonated(Request $request): bool;

    /** The signed-in actor as the user menu names it, shown on the consent page (D241): 1 to 255 characters. */
    public function account(Authenticatable $user): string;

    /** The consent page's path, where the authorization endpoint sends the browser (D241 item 1). */
    public function consentUrl(): string;

    /**
     * The hosts of client metadata document URLs the operator trusts: such a client is shown
     * verified when its redirect is `https` on a trusted host too (never loopback, D243 item 4).
     *
     * @return list<string>
     */
    public function trustedClientHosts(): array;

    /**
     * The `https` redirect hosts agents may use when the application restricts them; null for
     * any public host. Lowercase ASCII host names (punycode), without port or trailing dot; an
     * empty list allows loopback redirects only, which are always allowed. A redirect elsewhere
     * is the error page at authorization and is refused at the consent page and decision;
     * grants already issued keep working until they end.
     *
     * @return ?list<string>
     */
    public function redirectHosts(): ?array;

    /**
     * When the actor of `$request` last signed in with a primary method (Unix seconds): an actor
     * with neither password nor two-factor approves more than `read` only within 5 minutes of
     * it. Null: such an actor approves `read` only.
     */
    public function signedInAt(Request $request): ?int;

    /** Personal token limits: how many an actor holds and their longest life by level (D243 item 3). */
    public function limits(): McpLimits;

    /** The call budget. */
    public function budget(): Budget;

    /** Records `$entry`; a throwable fails the call as `internal`. */
    public function audit(Authenticatable $user, CallAudit $entry): void;
}
