<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Uri\WhatWg\Url;
use Xite\Xitekit\Core\Auth\AuthForms;
use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\ChangeLog\Origin;
use Xite\Xitekit\Core\Mcp\OAuth\Metadata;
use Xite\Xitekit\Core\Mcp\OAuth\Uri;
use Xite\Xitekit\Core\Mcp\Redact;
use Xite\Xitekit\Core\Mcp\StepUp;
use Xite\Xitekit\Core\Mcp\Tool;
use Xite\Xitekit\Core\Mcp\ToolError;
use Xite\Xitekit\Core\Mcp\ToolErrorCode;
use Xite\Xitekit\Core\Mcp\ToolKind;
use Xite\Xitekit\Laravel\ChangeLog\Origins;
use Xite\Xitekit\Laravel\Http\Middleware\TwoFactorGuard;
use Xite\Xitekit\Laravel\Spatie\ChangeLog;
use Xite\Xitekit\Laravel\TwoFactor;

/**
 * The `/mcp` endpoint (D243): bearer authentication before the body is read, the step-up
 * answer, budgets, the audit, and a stateless Streamable HTTP transport of JSON-RPC with JSON
 * answers only (no SSE, no sessions). Register it with {@see routes()}, outside the `web`
 * group: no session, no CSRF.
 */
final class McpServer
{
    /** The protocol versions served, oldest first; `initialize` answers the asked one when served, else the newest. */
    public const array PROTOCOL_VERSIONS = ['2024-11-05', '2025-03-26', '2025-06-18', '2025-11-25'];

    /** Refused bearer tokens from one address (an IPv6 /64) per minute before further refused ones answer `429`. */
    public const int FAILED_AUTH_PER_MINUTE = 30;

    /** The audited arguments of one call, serialized; larger ones are reduced value by value. */
    public const int AUDIT_ARGS_BYTES = 16384;

    /** How long a call slot is held at most, if the process ends without freeing it. */
    private const int SLOT_SECONDS = 300;

    /** Guard arguments, always kept whole in the audit (reduced when not a short scalar). */
    private const array GUARD_ARGUMENTS = ['dry_run', 'idempotency_key', 'confirm', 'reason', 'confirm_token'];

    private readonly string $resource;

    private readonly string $issuer;

    private readonly bool $allowHttp;

    private ?string $resourceMetadata;

    /** @var list<string> */
    private array $origins = [];

    private readonly McpTokens $tokens;

    private readonly McpDatabase $db;

    private readonly McpGuards $guards;

    /** @throws InvalidArgumentException when the MCP URL or the issuer is not an absolute `https` URL (`http` only on a loopback host) without query or fragment */
    public function __construct(private readonly McpApp $app, ?McpDatabase $db = null)
    {
        $url = $app->mcpUrl();
        $loopback = preg_match('~^http://(localhost|127\.0\.0\.1|\[::1\])(:[0-9]+)?(/|$)~D', $url) === 1;
        $resource = Uri::canonicalResource($url, $loopback);
        $issuer = Uri::canonicalResource($app->issuer(), $loopback);
        if ($resource === null || $issuer === null || strlen($resource) > 255) {
            throw new InvalidArgumentException('mcp: the MCP URL and the issuer must be absolute https URLs without query or fragment, the URL at most 255 bytes');
        }
        $path = '/'.trim((string) Url::parse($resource)?->getPath(), '/');
        if (self::endpoint() !== $path) {
            throw new InvalidArgumentException('mcp: `xitekit.mcp.path` must be the path of the MCP URL');
        }
        if (rtrim((string) Url::parse($issuer)?->getPath(), '/') !== self::oauthBase()) {
            throw new InvalidArgumentException('mcp: `xitekit.mcp.oauth_path` must be the path of the issuer');
        }
        self::checkCache();
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $app->userType())) {
            throw new InvalidArgumentException('mcp: the user type is 1 to 64 letters, digits, `_` or `-`');
        }
        $this->resource = $resource;
        $this->issuer = $issuer;
        $this->allowHttp = $loopback;
        // Agents find the authorization server from the challenge (RFC 9728 §5.1).
        $metadata = Metadata::wellKnown($resource, 'oauth-protected-resource');
        $this->resourceMetadata = $metadata !== null && str_starts_with($metadata, 'https://') ? $metadata : null;
        $db ??= new McpDatabase;
        $this->db = $db;
        $this->tokens = new McpTokens($db);
        $this->guards = new McpGuards($db);
    }

    /**
     * Registers `POST` on `xitekit.mcp.path`, and `GET` and `DELETE` answering `405`, outside
     * any middleware group, served by the container's `McpServer` (bind it as a singleton in a
     * service provider). Call it from a routes file loaded without the `web` group.
     */
    public static function routes(): void
    {
        $path = self::endpoint() ?? throw new InvalidArgumentException('mcp: set `xitekit.mcp.path` before registering the MCP routes');
        Route::post($path, [McpRoutes::class, 'serve']);
        Route::match(['GET', 'DELETE'], $path, [McpRoutes::class, 'methodNotAllowed']);
    }

    /**
     * The endpoint path from `xitekit.mcp.path`; null while MCP is off. A path with anything but
     * unreserved characters and slashes (a query, a route parameter) is refused at start-up.
     * The path is the whole URL path: an app under a base path or inside a route prefix sets
     * it with that prefix.
     */
    public static function endpoint(): ?string
    {
        $path = config('xitekit.mcp.path');
        if ($path === null || $path === '') {
            return null;
        }
        if (! is_string($path) || preg_match('~^/?[A-Za-z0-9._\~/-]*$~D', $path) !== 1) {
            throw new InvalidArgumentException('mcp: `xitekit.mcp.path` must be a plain path');
        }

        return '/'.trim($path, '/');
    }

    /**
     * The path of the issuer, under which the OAuth endpoints live: `xitekit.mcp.oauth_path`,
     * else the MCP path without its last `/mcp` segment (the default issuer), else the root
     * (`''`).
     */
    public static function oauthBase(): string
    {
        $path = config('xitekit.mcp.oauth_path');
        if ($path !== null && $path !== '') {
            if (! is_string($path) || preg_match('~^/?[A-Za-z0-9._\~/-]*$~D', $path) !== 1) {
                throw new InvalidArgumentException('mcp: `xitekit.mcp.oauth_path` must be a plain path');
            }

            return rtrim('/'.trim($path, '/'), '/');
        }
        $endpoint = self::endpoint() ?? '';

        return str_ends_with($endpoint, '/mcp') ? substr($endpoint, 0, -4) : '';
    }

    /** Whether `$path` is the MCP endpoint: the only path that takes an MCP bearer token. */
    public static function isEndpoint(string $path): bool
    {
        $endpoint = self::endpoint();

        return $endpoint !== null && '/'.trim($path, '/') === $endpoint;
    }

    /**
     * Whether `$request` is a `POST` to the revocation endpoint that {@see oauthRoutes()}
     * registered: the one request whose body `token` may be an MCP token (RFC 7009). Its
     * Authorization and query are still refused like anywhere else.
     */
    public static function isRevocation(Request $request): bool
    {
        if (! $request->isMethod('POST') || self::endpoint() === null) {
            return false;
        }
        if ('/'.trim($request->getPathInfo(), '/') !== self::oauthBase().Metadata::REVOKE_PATH) {
            return false;
        }
        $route = app('router')->getRoutes()->getByAction(McpRoutes::class.'@oauthRevoke');

        return $route !== null && in_array('POST', $route->methods(), true);
    }

    /**
     * Registers the authorization server's back channel outside any middleware group: the
     * discovery documents (`GET`, CORS-open), `POST` token and `POST` revoke under
     * {@see oauthBase()}. The authorize endpoint and the consent page go in the `web` group.
     */
    public static function oauthRoutes(): void
    {
        $endpoint = self::endpoint() ?? throw new InvalidArgumentException('mcp: set `xitekit.mcp.path` before registering the OAuth routes');
        $base = self::oauthBase();
        foreach ([$base.Metadata::TOKEN_PATH, $base.Metadata::REVOKE_PATH] as $path) {
            foreach (Route::getRoutes()->getRoutes() as $route) {
                if ($route->uri() === ltrim($path, '/') && in_array('POST', $route->methods(), true)) {
                    // Another package (Passport) took it: an MCP refresh token must never reach it.
                    throw new InvalidArgumentException("mcp: POST {$path} is already a route; set `xitekit.mcp.oauth_path` (and the issuer) to another path");
                }
            }
        }
        Route::get('/.well-known/oauth-authorization-server'.$base, [McpRoutes::class, 'authorizationServerMetadata']);
        if ($base !== '') {
            // Clients that append the well-known suffix to the issuer instead of inserting it.
            Route::get($base.'/.well-known/oauth-authorization-server', [McpRoutes::class, 'authorizationServerMetadata']);
        }
        Route::get('/.well-known/oauth-protected-resource'.$endpoint, [McpRoutes::class, 'protectedResourceMetadata']);
        Route::get('/.well-known/oauth-protected-resource', [McpRoutes::class, 'protectedResourceMetadata']);
        Route::post($base.Metadata::TOKEN_PATH, [McpRoutes::class, 'oauthToken']);
        Route::post($base.Metadata::REVOKE_PATH, [McpRoutes::class, 'oauthRevoke']);
    }

    /**
     * Registers the authorization server's front channel for the signed-in actor: `GET
     * /oauth/authorize` under {@see oauthBase()}, the consent page at the bound app's
     * {@see McpApp::consentUrl()} and its decision `POST` {@see AuthForms::AUTH_CONSENT}. Call
     * it inside the application's `web` group with its authentication middleware and
     * {@see TwoFactorGuard} (a guest goes to the sign-in page and comes back), after binding the
     * `McpServer`. With a {@see TwoFactor} bound, a session of an enrolled actor that has not
     * passed its factor is refused here too.
     */
    public static function consentRoutes(): void
    {
        self::endpoint() ?? throw new InvalidArgumentException('mcp: set `xitekit.mcp.path` before registering the consent routes');
        $server = app()->bound(self::class) ? app(self::class) : throw new InvalidArgumentException('mcp: bind the McpServer before registering the consent routes');
        $authorize = self::oauthBase().Metadata::AUTHORIZE_PATH;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->uri() === ltrim($authorize, '/') && in_array('GET', $route->methods(), true)) {
                // Another package (Passport) took it.
                throw new InvalidArgumentException("mcp: GET {$authorize} is already a route; set `xitekit.mcp.oauth_path` (and the issuer) to another path");
            }
        }
        Route::get($authorize, [McpRoutes::class, 'oauthAuthorize']);
        Route::get(McpConsent::checkedConsentUrl($server->app()->consentUrl()), [McpRoutes::class, 'consentPage']);
        Route::post(AuthForms::AUTH_CONSENT, [McpRoutes::class, 'consentDecision']);
    }

    /** The authorization server's back channel. */
    public function oauth(): McpOAuth
    {
        return new McpOAuth($this, $this->db);
    }

    /**
     * Registers the `profile.mcp` actions, `POST` {@see AuthForms::PROFILE_MCP}`/{path}`, and
     * with `$page` the section as its own page at that path. Call it inside the application's
     * `web` group with its authentication middleware and {@see TwoFactorGuard}, after binding
     * the `McpServer`. To embed the section in a profile page instead, render
     * `McpProfile::form()`.
     */
    public static function profileRoutes(?string $page = null): void
    {
        self::endpoint() ?? throw new InvalidArgumentException('mcp: set `xitekit.mcp.path` before registering the profile routes');
        Route::post(AuthForms::PROFILE_MCP.'/{path}', [McpRoutes::class, 'profileAction'])->where('path', '[a-z0-9/]+');
        if ($page !== null) {
            Route::get(McpConsent::checkedConsentUrl($page), [McpRoutes::class, 'profilePage']);
        }
    }

    /** The owner `$user` stands for; null when it is not an actor of the app's user type ({@see McpApp::owns()}) or its id cannot own tokens. */
    public function ownerOf(Authenticatable $user): ?Owner
    {
        return $this->app->owns($user) ? Owner::of($this->app->userType(), $user) : null;
    }

    /**
     * Ends every MCP token and OAuth grant of `$user` (D243 item 8), on the server's database:
     * the package calls it on a password change or reset and on two-factor turned off; call it
     * when the actor is blocked or deleted, or their second factor is reset another way. Returns
     * how many tokens were live; 0 for a user that is not an MCP actor.
     */
    public function revokeAll(Authenticatable $user): int
    {
        $owner = $this->ownerOf($user);

        return $owner === null ? 0 : $this->tokens->revokeAll($owner);
    }

    /**
     * {@see revokeAll()} for a lifecycle change that must not leave access behind: retried
     * once, then logged (with the actor, never a secret) and thrown.
     */
    public function revokeAllOrFail(Authenticatable $user): void
    {
        try {
            $this->revokeAll($user);
        } catch (Throwable) {
            try {
                $this->revokeAll($user);
            } catch (Throwable $failure) {
                $owner = $this->ownerOf($user);
                Log::critical('xitekit: the MCP tokens of a changed account were not revoked', ['user_type' => $owner?->userType, 'user_id' => $owner?->userId]);

                throw $failure;
            }
        }
    }

    /** The `profile.mcp` section. */
    public function profile(): McpProfile
    {
        return new McpProfile($this, $this->db);
    }

    /** The authorization server's front channel. */
    public function consent(): McpConsent
    {
        return new McpConsent($this, $this->db);
    }

    /**
     * Budgets, failed-token throttles and spent confirm nonces live in the cache: a store that
     * forgets between requests (`array`) or never keeps (`null`) would void them all.
     */
    private static function checkCache(): void
    {
        if (app()->environment('testing')) {
            return;
        }
        $limiter = config('cache.limiter');
        foreach ([Cache::getStore(), Cache::store(is_string($limiter) ? $limiter : null)->getStore()] as $store) {
            if ($store instanceof ArrayStore || $store instanceof NullStore) {
                throw new InvalidArgumentException('mcp: the cache store and the rate limiter store must be shared and durable (Redis, database, file), not array or null');
            }
        }
    }

    /** Accepts browser requests whose `Origin` is one of `$origins` (`scheme://host[:port]`); any other `Origin` answers `403` (DNS rebinding). Agents send none. */
    public function allowedOrigins(string ...$origins): self
    {
        $this->origins = array_values(array_map(self::originOf(...), $origins));

        return $this;
    }

    /** The URL of the protected resource metadata named in every challenge; default the path-inserted well-known URL of the resource (`https` only). */
    public function resourceMetadata(string $url): self
    {
        if (! str_starts_with($url, 'https://') || strlen($url) <= 8 || preg_match('/["\\\\\s\p{Cc}]/u', $url) === 1) {
            throw new InvalidArgumentException('mcp: resource_metadata must be an absolute https URL without quotes, backslashes or spaces');
        }
        $this->resourceMetadata = $url;

        return $this;
    }

    /** Our canonical resource (RFC 8707): the audience every OAuth token is bound to. */
    public function resource(): string
    {
        return $this->resource;
    }

    /** The authorization server's canonical issuer. */
    public function issuer(): string
    {
        return $this->issuer;
    }

    /** Whether `http` resources are accepted: only for a loopback development MCP URL. */
    public function allowHttp(): bool
    {
        return $this->allowHttp;
    }

    public function app(): McpApp
    {
        return $this->app;
    }

    /**
     * Serves one MCP request: `403` for a foreign `Origin`; `401` without a live token of an
     * actor who may use MCP now (`429` once an address presented many refused tokens; a valid
     * token is never held back by others' failures); `429` over the principal's request
     * budget; `413` over the body budget; `403 insufficient_scope` for a permitted tool above
     * the token's level; otherwise the JSON-RPC answer.
     */
    public function handle(Request $request): Response
    {
        // D249 item 5: the writes of a tool call are logged as `mcp`.
        return Origins::run(Origin::Mcp, fn (): Response => $this->serve($request));
    }

    private function serve(Request $request): Response
    {
        if (! $this->originAllowed($request)) {
            return self::plain(403, 'forbidden', 'The Origin is not allowed.');
        }
        $session = $this->authenticate($request);
        if (is_int($session)) {
            return self::tooMany($session);
        }
        if ($session === null) {
            if (! self::presented($request)) {
                return $this->unauthorized(false);
            }
            Log::warning('xitekit: MCP bearer token refused');
            $wait = self::failedAuthentication((string) $request->ip());

            return $wait === null ? $this->unauthorized(true) : self::tooMany($wait);
        }
        $body = $request->getContent();
        if (strlen($body) > $this->app->budget()->maxBody) {
            return self::plain(413, 'payload_too_large', 'The request body is too large.');
        }
        if (! self::accepts($request)) {
            return self::plain(406, 'not_acceptable', 'The client must accept both application/json and text/event-stream.');
        }
        if (! self::isJson((string) $request->headers->get('Content-Type'))) {
            return self::plain(415, 'unsupported_media_type', 'The Content-Type must be application/json.');
        }
        try {
            $message = json_decode($body, false, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return self::rpcError(null, -32700, 'Parse error', 400);
        }

        return $this->message($request, $session, $message);
    }

    private function message(Request $request, McpSession $session, mixed $message): Response
    {
        if (! $message instanceof stdClass || ($message->jsonrpc ?? null) !== '2.0') {
            return self::rpcError(null, -32600, 'Invalid Request', 400);
        }
        $hasId = property_exists($message, 'id');
        $rawId = $message->id ?? null;
        $id = is_int($rawId) || is_string($rawId) ? $rawId : null;
        if ($hasId && $id === null) {
            return self::rpcError(null, -32600, 'Invalid Request', 400);
        }
        $method = $message->method ?? null;
        if (! is_string($method)) {
            // A response or an error: a stateless server asked nothing.
            return self::rpcError($id, -32600, 'Invalid Request', 400);
        }
        $params = $message->params ?? new stdClass;
        if (! $params instanceof stdClass) {
            return self::rpcError($id, -32602, 'Invalid params', 400);
        }
        $header = $request->headers->get('MCP-Protocol-Version');
        $asked = $params->protocolVersion ?? null;
        if ($method === 'initialize') {
            if (! is_string($asked) || ($header !== null && $header !== $asked)) {
                return self::rpcError($id, -32602, 'Invalid params', 400);
            }
        } elseif ($header !== null && ! in_array($header, self::PROTOCOL_VERSIONS, true)) {
            return self::rpcError($id, -32600, 'Unsupported protocol version', 400);
        }
        if ($id === null) {
            return new Response('', 202);
        }
        if ($method === 'tools/call') {
            $name = $params->name ?? null;
            $args = $params->arguments ?? null;
            if (! is_string($name) || ($args !== null && ! $args instanceof stdClass)) {
                return self::rpcError($id, -32602, 'Invalid params', 200);
            }
            $level = $this->stepUp($session, $name);
            if ($level !== null) {
                $wait = $this->refuseStepUp($session, $name, $args);

                return $wait === null ? $this->insufficientScope($level) : self::tooMany($wait);
            }

            return self::rpcResult($id, $this->callResult($session, $name, $args ?? new stdClass));
        }

        return match ($method) {
            'initialize' => self::rpcResult($id, $this->initialize(is_string($asked) ? $asked : '')),
            'ping' => self::rpcResult($id, new stdClass),
            'tools/list' => self::rpcResult($id, ['tools' => array_map(self::describe(...), $this->app->registry()->listed($session->caller($this->guards)))]),
            default => self::rpcError($id, -32601, 'Method not found', 404),
        };
    }

    /** @return array<string, mixed> */
    private function initialize(string $asked): array
    {
        $info = $this->app->info();
        $result = [
            'protocolVersion' => in_array($asked, self::PROTOCOL_VERSIONS, true) ? $asked : self::PROTOCOL_VERSIONS[array_key_last(self::PROTOCOL_VERSIONS)],
            'capabilities' => ['tools' => new stdClass],
            'serverInfo' => ['name' => $info->name, 'version' => $info->version],
        ];
        if ($info->instructions !== null) {
            $result['instructions'] = $info->instructions;
        }

        return $result;
    }

    /** @return McpSession|int|null the session, the seconds to wait over the request budget, or null when refused */
    private function authenticate(Request $request): McpSession|int|null
    {
        $presented = self::bearer($request);
        // Header only: a token in the query or the body is refused, never used (D243 item 3).
        if ($presented === null || self::inQuery($request)) {
            return null;
        }
        $token = $this->tokens->authenticate($presented, $this->resource);
        if ($token === null || $token->owner->userType !== $this->app->userType()) {
            return null;
        }
        $principal = $token->principal();
        if ($principal === null) {
            return null;
        }
        // Charged before the actor is loaded, so a principal over budget costs one lookup.
        $wait = self::attempt('xkmcp:budget:'.hash('sha256', $principal->key()).':requests', $this->app->budget()->requests);
        if ($wait !== null) {
            return $wait;
        }
        $user = $this->app->user($token->owner->userId);
        if ($user === null) {
            return null;
        }
        $cap = $this->app->maxLevel($user);
        if ($cap->level() === null) {
            // A cap of none ends every grant and token at its first refused call (D243 item 6):
            // restoring the cap later does not bring them back.
            $this->tokens->revokeAll($token->owner);

            return null;
        }
        $permissions = [];
        foreach ($this->app->permissions($user) as $permission) {
            $permissions[$permission] = true;
        }
        $this->tokens->touch($token, $request->ip(), $request->userAgent());
        $requestId = (string) $request->headers->get('X-Request-Id');

        return new McpSession($user, $principal, $token->level, $cap, $permissions, preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $requestId) === 1 ? $requestId : Str::random(26));
    }

    /** The level a `tools/call` of `$name` needs above the token's, for a tool the actor may call: said before the JSON-RPC answer. */
    private function stepUp(McpSession $session, string $name): ?McpLevel
    {
        try {
            $this->app->registry()->decide($session->caller($this->guards), $name);

            return null;
        } catch (StepUp $stepUp) {
            return $stepUp->level;
        } catch (ToolError) {
            return null;
        }
    }

    /**
     * A `tools/call` refused by the step-up answer: charged to the read budget and audited as
     * denied, so probing above the level is visible and bounded. Over the budget it answers the
     * wait instead, audited once a minute like any throttled call.
     */
    private function refuseStepUp(McpSession $session, string $name, ?stdClass $args): ?int
    {
        $started = hrtime(true);
        $wait = null;
        try {
            $this->throttle($session, ToolKind::Read, false);
            $entry = $this->entry($session, $name, $args, $started, 'denied', ToolErrorCode::Forbidden, false, false);
        } catch (ToolError $error) {
            $throttled = $error->kind === ToolErrorCode::RateLimited;
            $wait = $throttled ? ($error->retryAfter ?? 1) : null;
            $entry = ! $throttled || $this->firstThrottledThisMinute($session) ? $this->entry($session, $name, $args, $started, 'error', $error->kind, false, $throttled) : null;
        }
        if ($entry !== null) {
            try {
                $this->app->audit($session->user, $entry);
            } catch (Throwable) {
                Log::error('xitekit: MCP call audit failed');
            }
        }

        return $wait;
    }

    /** @return array<string, mixed> one tool call as a `tools/call` result: budgets, the slot, the tool with its guards, the audit */
    private function callResult(McpSession $session, string $name, stdClass $args): array
    {
        try {
            return self::structured($this->call($session, $name, $args), false);
        } catch (ToolError $error) {
            return self::structured((object) ['error' => (object) $error->toArray()], true);
        }
    }

    /** @throws ToolError */
    private function call(McpSession $session, string $name, stdClass $args): mixed
    {
        $started = hrtime(true);
        $caller = $session->caller($this->guards);
        $tool = null;
        try {
            $tool = $this->app->registry()->decide($caller, $name);
        } catch (StepUp|ToolError) {
        }
        $audited = $tool instanceof Tool ? $name : 'unknown';
        try {
            $this->throttle($session, $tool instanceof Tool ? $tool->kind : ToolKind::Read, $tool instanceof Tool && $tool->isOpenWorld());
        } catch (ToolError $error) {
            $throttled = $error->kind === ToolErrorCode::RateLimited;
            if (! $throttled || $this->firstThrottledThisMinute($session)) {
                try {
                    $this->app->audit($session->user, $this->entry($session, $audited, $args, $started, 'error', $error->kind, false, $throttled));
                } catch (Throwable) {
                    Log::error('xitekit: MCP call audit failed');
                }
            }

            throw $error;
        }
        $replayed = false;
        $value = null;
        $failure = null;
        try {
            $slot = $this->slot($session);
        } catch (Throwable) {
            Log::error('xitekit: an MCP call slot could not be taken');
            $slot = false;
        }
        if ($slot === false) {
            $failure = ToolError::internal();
        } elseif ($slot === null) {
            $failure = ToolError::rateLimited(1);
        } else {
            try {
                // D249 item 5: a logged write of the tool names the token's user as its causer.
                $ran = ChangeLog::withCauser($session->user, fn () => $this->app->registry()->call($caller, $name, $this->app->context($session->user, $session->principal, $session->requestId), $args));
                $value = $ran->value;
                $replayed = $ran->replayed;
            } catch (StepUp $stepUp) {
                $failure = ToolError::of(ToolErrorCode::Forbidden, "This tool needs the {$stepUp->level->scope()} scope.");
            } catch (ToolError $error) {
                $failure = $error;
            } catch (Throwable $error) {
                $failure = ToolError::internal($error);
            } finally {
                try {
                    $slot->release();
                } catch (Throwable) {
                    Log::error('xitekit: an MCP call slot was not freed');
                }
            }
        }
        if ($failure?->kind === ToolErrorCode::Internal && ! $replayed && $failure->getPrevious() !== null) {
            try {
                report($failure->getPrevious());
            } catch (Throwable) {
                Log::error('xitekit: an MCP call failure was not reported');
            }
        }
        try {
            $this->app->audit($session->user, $this->entry($session, $audited, $args, $started, self::outcome($failure?->kind), $failure?->kind, $replayed, false));
        } catch (Throwable) {
            Log::error('xitekit: MCP call audit failed');

            throw ToolError::internal();
        }
        if ($failure !== null) {
            throw $failure;
        }

        return $value;
    }

    /**
     * Counts one call against the principal's budget and the actor's (twice the principal's,
     * across all their grants and tokens).
     *
     * @throws ToolError rate_limited, or internal when the limiter fails
     */
    private function throttle(McpSession $session, ToolKind $kind, bool $openWorld): void
    {
        $budget = $this->app->budget();
        [$bucket, $perMinute] = match (true) {
            $kind === ToolKind::Read && ! $openWorld => ['read', $budget->reads],
            $kind === ToolKind::Write && ! $openWorld => ['write', $budget->writes],
            default => ['destructive', $budget->destructive],
        };
        $actor = hash('sha256', $this->app->userType()."\0".$session->principal->actor);
        foreach ([
            ['xkmcp:budget:'.hash('sha256', $session->principal->key()).":{$bucket}", $perMinute],
            ["xkmcp:budget:actor:{$actor}:{$bucket}", $perMinute * 2],
        ] as [$key, $limit]) {
            try {
                $wait = self::attempt($key, $limit);
            } catch (Throwable) {
                Log::error('xitekit: MCP rate limiter failed');

                throw ToolError::internal();
            }
            if ($wait !== null) {
                throw ToolError::rateLimited($wait);
            }
        }
    }

    /**
     * One running call of the principal: a slot of the concurrency budget held as a cache lock
     * with an owner, freed after the call (only by its holder) or by its lease after a crash;
     * null when every slot is taken.
     */
    private function slot(McpSession $session): ?Lock
    {
        $principal = hash('sha256', $session->principal->key());
        for ($at = 0; $at < $this->app->budget()->concurrency; $at++) {
            $lock = Cache::lock("xkmcp:running:{$principal}:{$at}", self::SLOT_SECONDS);
            if ($lock->get() === true) {
                return $lock;
            }
        }

        return null;
    }

    /** Whether this is the principal's first throttled call this minute: a flood writes one audit entry a minute, never one per call. */
    private function firstThrottledThisMinute(McpSession $session): bool
    {
        try {
            return Cache::add('xkmcp:throttled:'.hash('sha256', $session->principal->key()).':'.intdiv(McpTokens::clock(), 60), true, 70);
        } catch (Throwable) {
            Log::error('xitekit: MCP throttle audit marker failed');

            return false;
        }
    }

    private function entry(McpSession $session, string $tool, ?stdClass $args, int $started, string $outcome, ?ToolErrorCode $code, bool $replayed, bool $throttled): CallAudit
    {
        return new CallAudit(
            $tool,
            $session->principal,
            $session->requestId,
            self::capped(Redact::value($args ?? new stdClass)),
            $outcome,
            $code,
            intdiv(hrtime(true) - $started, 1_000_000),
            $replayed,
            ($args->dry_run ?? null) === true,
            $throttled,
        );
    }

    /**
     * Redacted arguments within {@see AUDIT_ARGS_BYTES}: guard arguments stay whole when short scalars; any other
     * top-level value over 1 KiB becomes its size and the digest of its redacted form; past 64
     * keys the rest is counted. Padding cannot hide the guard arguments or the keys.
     */
    private static function capped(mixed $redacted): mixed
    {
        $size = strlen(self::json($redacted));
        if ($size <= self::AUDIT_ARGS_BYTES) {
            return $redacted;
        }
        if (! $redacted instanceof stdClass) {
            return (object) ['bytes' => $size, 'sha256' => Redact::canonicalSha256($redacted)];
        }
        $all = get_object_vars($redacted);
        $kept = [];
        foreach ($all as $key => $value) {
            $key = (string) $key;
            if (in_array($key, self::GUARD_ARGUMENTS, true)) {
                $bytes = strlen(self::json($value));
                $kept[$key] = is_scalar($value) && $bytes <= 1024 ? $value : (object) ['bytes' => $bytes, 'sha256' => Redact::canonicalSha256($value)];

                continue;
            }
            if (count($kept) >= 64) {
                continue;
            }
            $bytes = strlen(self::json($value));
            $kept[$key] = $bytes > 1024 ? (object) ['bytes' => $bytes, 'sha256' => Redact::canonicalSha256($value)] : $value;
        }
        if (count($kept) < count($all)) {
            $kept['_omitted_keys'] = count($all) - count($kept);
        }

        return (object) $kept;
    }

    private static function outcome(?ToolErrorCode $code): string
    {
        return match ($code) {
            null => 'ok',
            ToolErrorCode::Forbidden => 'denied',
            ToolErrorCode::Invalid, ToolErrorCode::ConfirmRequired, ToolErrorCode::ConfirmInvalid => 'invalid',
            default => 'error',
        };
    }

    /** @return array<string, mixed> */
    private static function describe(Tool $tool): array
    {
        return ['name' => $tool->name, 'description' => $tool->description, 'inputSchema' => $tool->inputSchema(), 'annotations' => $tool->annotations()];
    }

    /** @return array<string, mixed> */
    private static function structured(mixed $value, bool $error): array
    {
        $result = ['content' => [['type' => 'text', 'text' => self::json($value)]]];
        if ($value instanceof stdClass) {
            $result['structuredContent'] = $value;
        }
        if ($error) {
            $result['isError'] = true;
        }

        return $result;
    }

    /** Counts a hit on `$key` within a minute; the seconds to wait once it is over `$limit`, else null. */
    private static function attempt(string $key, int $limit): ?int
    {
        if (RateLimiter::increment($key, 60) > $limit) {
            return max(1, RateLimiter::availableIn($key));
        }

        return null;
    }

    /** Counts a refused bearer token of `$ip` (IPv6 by its /64); the wait once the address is over {@see FAILED_AUTH_PER_MINUTE}. */
    private static function failedAuthentication(string $ip): ?int
    {
        try {
            return self::attempt('xkmcp:auth-failed:'.hash('sha256', self::addressKey($ip)), self::FAILED_AUTH_PER_MINUTE);
        } catch (Throwable) {
            Log::error('xitekit: MCP rate limiter failed');

            return null;
        }
    }

    private function originAllowed(Request $request): bool
    {
        $origin = $request->headers->get('Origin');
        if ($origin === null) {
            return true;
        }
        if ($origin === 'null') {
            return in_array('null', $this->origins, true);
        }
        $url = Url::parse($origin);
        if ($url === null || ! in_array($url->getScheme(), ['http', 'https'], true)) {
            return false;
        }

        return in_array($url->getScheme().'://'.$url->getAsciiHost().($url->getPort() === null ? '' : ':'.$url->getPort()), $this->origins, true);
    }

    /** An allowlist entry as `scheme://host[:port]` (default port dropped), or `null`. */
    private static function originOf(string $origin): string
    {
        $origin = trim($origin);
        if ($origin === 'null') {
            return 'null';
        }
        $url = Url::parse($origin);
        if ($url === null || ! in_array($url->getScheme(), ['http', 'https'], true) || ! in_array($url->getPath(), ['', '/'], true)
            || $url->getQuery() !== null || $url->getFragment() !== null || ($url->getUsername() ?? '') !== '') {
            throw new InvalidArgumentException('mcp: an allowed origin is `scheme://host[:port]`');
        }

        return $url->getScheme().'://'.$url->getAsciiHost().($url->getPort() === null ? '' : ':'.$url->getPort());
    }

    /** The bearer secret of the `Authorization` header (one header, scheme any case). */
    private static function bearer(Request $request): ?string
    {
        $headers = $request->headers->all('authorization');
        if (count($headers) !== 1 || ! is_string($headers[0])) {
            return null;
        }

        return preg_match('/^Bearer +([\x21-\x7e]+)$/Di', trim($headers[0]), $match) === 1 ? $match[1] : null;
    }

    private static function presented(Request $request): bool
    {
        return $request->headers->has('Authorization') || self::inQuery($request);
    }

    /** Whether the query carries an access token: refused even beside a valid header. */
    private static function inQuery(Request $request): bool
    {
        $query = $request->server->get('QUERY_STRING');
        $query = is_string($query) ? rawurldecode($query) : '';

        return stripos($query, 'access_token') !== false || stripos($query, 'xkmcp_') !== false;
    }

    private static function accepts(Request $request): bool
    {
        $json = false;
        $sse = false;
        foreach (explode(',', (string) $request->headers->get('Accept')) as $range) {
            $parts = array_map('trim', explode(';', $range));
            $type = strtolower($parts[0]);
            $zero = array_any(array_slice($parts, 1), static fn (string $param): bool => preg_match('/^q\s*=\s*0(\.0{0,3})?$/Di', $param) === 1);
            if ($zero) {
                continue;
            }
            $json = $json || $type === 'application/json';
            $sse = $sse || $type === 'text/event-stream';
        }

        return $json && $sse;
    }

    private static function isJson(string $contentType): bool
    {
        return strtolower(trim(explode(';', $contentType)[0])) === 'application/json';
    }

    private function challenge(?string $error, ?string $scope): string
    {
        $parts = [];
        if ($error !== null) {
            $parts[] = "error=\"{$error}\"";
        }
        if ($scope !== null) {
            $parts[] = "scope=\"{$scope}\"";
        }
        if ($this->resourceMetadata !== null) {
            $parts[] = "resource_metadata=\"{$this->resourceMetadata}\"";
        }

        return $parts === [] ? 'Bearer' : 'Bearer '.implode(', ', $parts);
    }

    private function unauthorized(bool $presented): Response
    {
        $response = self::plain(401, 'unauthorized', 'A valid MCP bearer token is required.');
        $response->headers->set('WWW-Authenticate', $this->challenge($presented ? 'invalid_token' : null, McpLevel::Read->scope()));

        return $response;
    }

    private function insufficientScope(McpLevel $level): Response
    {
        $scope = $level->scope();
        $response = self::answer(403, ['error' => 'insufficient_scope', 'message' => "This tool needs the {$scope} scope.", 'scope' => $scope]);
        $response->headers->set('WWW-Authenticate', $this->challenge('insufficient_scope', $scope));

        return $response;
    }

    private static function tooMany(int $retryAfter): Response
    {
        $response = self::answer(429, ['error' => 'rate_limited', 'message' => 'Too many requests.', 'retry_after' => $retryAfter]);
        $response->headers->set('Retry-After', (string) $retryAfter);

        return $response;
    }

    /** The throttle subject of `$ip`: an IPv6 address by its /64, a mapped IPv4 address as IPv4. */
    public static function addressKey(string $ip): string
    {
        $packed = str_contains($ip, "\0") ? false : @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return $ip;
        }

        return str_starts_with($packed, str_repeat("\0", 10)."\xff\xff") ? (string) inet_ntop(substr($packed, 12)) : bin2hex(substr($packed, 0, 8)).'::/64';
    }

    /** The route action of `GET` and `DELETE` on the endpoint. */
    public static function methodNotAllowed(): Response
    {
        $response = self::plain(405, 'method_not_allowed', 'Use POST.');
        $response->headers->set('Allow', 'POST');

        return $response;
    }

    private static function plain(int $status, string $error, string $message): JsonResponse
    {
        return self::answer($status, ['error' => $error, 'message' => $message]);
    }

    private static function rpcResult(int|string $id, mixed $result): JsonResponse
    {
        return self::answer(200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private static function rpcError(int|string|null $id, int $code, string $message, int $status): JsonResponse
    {
        return self::answer($status, ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
    }

    /** @param array<string, mixed> $body */
    private static function answer(int $status, array $body): JsonResponse
    {
        return new JsonResponse($body, $status, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function json(mixed $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException) {
            return 'null';
        }
    }
}
