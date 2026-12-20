# MCP server with OAuth

This guide adds an MCP server to a Laravel application built on xitekit-php (D241–D243). AI agents
such as Claude, ChatGPT, Gemini or a local client connect to it by signing in with OAuth or by
using a personal token. The application writes only its tools and a few hooks; the package owns:

- the protocol (stateless Streamable HTTP, JSON-RPC without an SDK);
- token checks, level caps, permission filtering, budgets and the call audit;
- the OAuth 2.1 authorization server: client ID metadata documents (CIMD), PKCE, consent,
  rotating refresh tokens and revocation;
- the consent page (`auth.consent`) and the profile section (`profile.mcp`).

The behaviour is the reference backend's (xitekit-rs `docs/guide/mcp.md`); the tests under
`tests/Feature/Adapter/Mcp/` are the working examples.

## How access works

- **Levels.** Every token or OAuth connection has a level: `read`, `write` or `full`. `read`
  reaches read tools, `write` adds write tools, `full` adds destructive and two-step tools.
- **Two caps.** The actor's cap (`McpApp::maxLevel()`) bounds what they can hold. The actor's own
  permissions (`McpApp::permissions()`) decide which tools they see and can call; a tool behind
  `admin.items.manage` is unknown to an actor without it, whatever the level.
- **Personal tokens.** Created in the profile, shown once, stored as SHA-256 only, living at most
  `limits()->maxDays` for their level.
- **OAuth connections.** One live grant per agent the actor approved. Access tokens last an hour;
  refresh tokens rotate, and reusing one ends the grant. A grant lives at most 180, 90 or 30 days
  for `read`, `write` or `full` (`grantDays()`).
- **When access ends.** A password change or reset and turning two-factor off end all MCP access
  of the actor (the package listens for its own events). Blocking or deleting the actor, and a
  password change of your own, are your calls to `McpServer::revokeAll()` (§5). A cap of `none`
  refuses everything; raising it again does not bring old access back.

## 1. Configuration and tables

```php
// config/xitekit.php
'mcp' => [
    'path' => '/mcp',        // null (the default) turns MCP off: every MCP token is refused
    'oauth_path' => null,    // the OAuth endpoints' base; default: the MCP path without `/mcp`
],
```

Publish and run the package migrations (`php artisan vendor:publish --tag=xitekit-migrations`):
they create `xk_mcp_tokens`, `xk_mcp_idempotency`, `xk_mcp_clients`, `xk_mcp_grants`,
`xk_mcp_codes` and `xk_mcp_requests` on SQLite, PostgreSQL and MySQL.

The cache must be shared and count atomically (Redis or the database store): budgets, slots,
spent confirm tokens and throttles live there. The server refuses the `array` and `null` stores
outside tests. `APP_KEY` seals confirm tokens.

## 2. Tools

A tool is a name, the permission it needs, a description, typed arguments and a closure that gets
your context. Call your existing domain actions from it: a tool holds no business logic.

```php
use Xite\Xitekit\Core\Mcp\{Args, Mode, Registry, Tool};

$registry = Registry::of(
    Tool::whoami('whoami', 'Who you are and what you may do.', fn (Ctx $ctx): array => ['id' => $ctx->user->id]),
    Tool::read('orders_list', 'admin.orders.view', 'Lists orders.', Args::make()->string('q', 'Search.'),
        fn (Ctx $ctx, array $args): array => OrderQueries::list($ctx->actor, $args)),
    Tool::write('orders_note', 'admin.orders.manage', 'Adds a note.', Args::make()->integer('order', required: true)->string('note', required: true),
        fn (Ctx $ctx, array $args, Mode $mode): array => OrderActions::note($ctx->actor, $args, $mode)),
);
```

| Builder | Level | Notes |
| --- | --- | --- |
| `Tool::whoami` | any | The only tool without a permission. |
| `Tool::read` | `read` | Must not change anything. |
| `Tool::write` | `write` | Gets `Mode::DryRun` or `Mode::Apply`; an `idempotency_key` replays the stored outcome for 24 hours. |
| `Tool::destructive` | `full` | Deletes or ends something; the agent confirms with a reason. |
| `Tool::twoStep` | `full` | The dry run answers a preview (with `blockers`) and a `confirm_token`; applying needs the token and the same preview. |

`->openWorld()` marks a tool that reaches outside the application (it counts against the
destructive budget). Tool names match `^[a-z][a-z0-9_]{0,63}$`; arguments must not use the
reserved names `dry_run`, `idempotency_key`, `confirm`, `reason` and `confirm_token`.

Never offer account-security tools over MCP: passwords, the second factor, MCP tokens, sessions,
roles. Mark any tool that touches them `->accountSecurity()` and `Registry::of()` refuses it;
`Registry::allowing()` is only for a reviewed exception, which must be two-step.

## 3. The hooks (`McpApp`)

Extend `McpAppDefaults` and implement the required hooks:

| Hook | What it answers |
| --- | --- |
| `registry()`, `info()` | The tools; the server's name, version and instructions. |
| `userType()` | Your name for the user model (`admin`), stored with every token. |
| `user($id)` | The actor if they may use MCP now: active, not blocked, not deleted. |
| `maxLevel($user)` | `McpMaxLevel::of(McpLevel::Write)`, or `McpMaxLevel::of(null)` for none. |
| `permissions($user)` | The actor's permissions as the tools name them, from the same source as the admin panel. |
| `context($user, $principal, $requestId)` | What a tool runs with (your actor value). |
| `mcpUrl()` | The absolute `https` endpoint, from configuration, never from `Host`; its path is `xitekit.mcp.path`. |
| `account($user)` | What the consent page shows as "signed in as" (1 to 255 characters). |
| `impersonated($request)` | `true` while someone acts as another actor: consent and profile answer `403`. |
| `owns($user)` | Whether `$user` is an actor of `userType()` (`$user instanceof Admin`): owners match by id alone, so a customer must never stand for the admin with the same id. |

Defaults you may override:

| Hook | Default |
| --- | --- |
| `issuer()` | `mcpUrl()` without its last `/mcp` segment, else its origin. |
| `grantDays()`, `refreshDays()` | 180/90/30 and 30/30/7 days by level. |
| `limits()` | 20 tokens; at most 365, 90 and 30 days. |
| `signedInAt($request)` | `null`. Return the primary sign-in time (Unix seconds): an actor without password or two-factor re-authenticates by a sign-in within the last 5 minutes (creating a token, raising a level, approving more than `read`). |
| `consentUrl()` | `/oauth/authorize/consent` (a plain local path). |
| `trustedClientHosts()` | `[]`. Metadata-document hosts whose agents (with an `https` redirect on a trusted host) are shown verified. |
| `redirectHosts()` | `null`: any public `https` host. A list accepts only those hosts; loopback redirects always pass. |
| `resolve($host)` | The system resolver. Every address must be public unicast, whatever it returns; override it in tests. |
| `audit($user, $entry)` | A log entry per tool call; a throwable fails the call. Store it in your activity log. |
| `oauthAudit($entry)` | A log entry per OAuth event (`mcp.oauth.authorized`, `.denied`, `.connected`, `.connection_ended`, `.connection_level`, `.connection_revoked`); never a token, code, `state` or redirect URI. |
| `notify($user, $event)` | A log entry. Tell the actor about `TokenCreated`, `TokenRaised`, `Connected`, `ConnectionRaised` and `ConnectionEnded`; it runs before the answer, so queue anything slow. |
| `budget()` | 120 reads, 30 writes, 10 destructive calls a minute, 4 at once, 300 requests a minute, 1 MiB bodies. |

Bind the server once in a service provider:

```php
$this->app->singleton(McpServer::class, fn () => new McpServer(new AppMcp)->allowedOrigins('https://agent.example.com'));
```

The constructor refuses a bad `mcpUrl()` or `issuer()`. Requests with an `Origin` header are
refused unless the origin is allowed.

## 4. Routes

```php
// routes loaded WITHOUT the web group (no session, no CSRF)
McpServer::routes();        // POST /mcp; GET and DELETE answer 405
McpServer::oauthRoutes();   // discovery documents, POST /oauth/token, POST /oauth/revoke

// routes/web.php
Route::middleware(['auth:admin', 'auth.session', TwoFactorGuard::class])->group(function () {
    McpServer::consentRoutes();               // GET /oauth/authorize, the consent page, POST /_xk/auth/consent
    McpServer::profileRoutes('/profile/mcp'); // POST /_xk/profile/mcp/{path}, and the page
});
```

Register the routes only when `xitekit.mcp.path` is set, and bind the server first. Use the
guard of the MCP actor's model (`owns()` refuses any other) and `auth.session`, so a password
change ends the actor's other sessions too. A guest who
opens an authorization link signs in and comes back. `oauthRoutes()` and `consentRoutes()` refuse
paths another package (Passport) already holds; move the issuer with `xitekit.mcp.oauth_path`.
To embed the section in your own profile page, render `$server->profile()->form($request, $user)`
(null means `403`), send that page `no-store`, and keep `profileRoutes()` without a page for its
actions.

## 5. Lifecycle duties

- The package ends all MCP access on its `PasswordChanged` event and Laravel's `PasswordReset`
  (after its own clean-ups), and inside `TwoFactor` before two-factor is turned off; a revocation
  that keeps failing fails the request (and leaves two-factor on). A listener of yours on those
  events that throws first skips it: keep yours from throwing. Turning MCP off
  (`xitekit.mcp.path` null) revokes nothing; tokens issued before come back when it is turned on
  again, so prune or revoke first. Call
  `app(McpServer::class)->revokeAll($user)` yourself when you block or delete an actor, when an
  administrator resets an actor's second factor (`TwoFactorStore::disable()` fires no event), or
  when you change a password without firing those events. `user()` returning null only refuses
  requests: a token works again once the actor is let back in. Blocking must also end the
  actor's sessions or set their cap to none, or a surviving browser session can still create a
  token.
- Schedule `xitekit:mcp:prune` hourly.
- There is no dynamic client registration. An agent without client metadata documents uses a
  pre-registered client: `php artisan xitekit:mcp:client:create "Agent" --redirect-uri=https://agent.example.com/callback [--confidential]`
  (a confidential client's secret is printed once); `xitekit:mcp:client:disable CLIENT_ID`
  stops its tokens at once.

## 6. Pages in the renderer

`auth.consent` and `profile.mcp` are xitekit presets: xitekit-vue renders them without your code.
The consent page is a full document in the auth layout, never framed (`X-Frame-Options: DENY`
and `frame-ancestors 'none'`). Re-authentication follows the spec: a fresh two-factor code for an
enrolled actor, else the current password (throttled with the password page), else a sign-in
within the last 5 minutes. Creating a token and raising a level always re-authenticate; only
approving `read` on the consent page needs none, so an actor without password or two-factor and
no recent sign-in approves `read` connections and nothing more.

## 7. Testing

- Fake client metadata documents with `Http::fake()` and override `resolve()` to return a public
  test address.
- Sign actors in with `Auth::login()`; with a `TwoFactor` bound, bind the session as the
  challenge would (`TwoFactor::bindSession()`), or the consent and profile refuse it.
- Run the tests on every database you deploy on: grants lock rows on PostgreSQL and MySQL.

## Checklist before turning it on

- `mcpUrl()` and `issuer()` come from configuration.
- `user()` refuses blocked and deleted actors, and every lifecycle event in §5 revokes.
- `permissions()` reads the admin panel's permissions, and every tool names one.
- No account-security tool; destructive tools are `destructive` or `twoStep`.
- `audit` and `oauthAudit` write to your activity log; `notify` queues.
- `xitekit:mcp:prune` is scheduled; the MCP and OAuth routes sit outside the `web` group, the
  consent and profile routes inside it behind the actor's `auth` guard, `auth.session` and
  `TwoFactorGuard`.
- `redirectHosts()` is set if only known agents may connect.
- The cache is shared and atomic.
