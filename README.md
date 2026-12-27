# xitekit-php

Laravel backend for xitekit: server-driven tables, forms, dashboards and detail pages over
Inertia, the PHP sibling of [xitekit-rs](https://github.com/xitedev/xitekit-rs).

Status: **1.4.0**, ready to tag: Packagist `xitedev/xitekit` publishes it once the owner
pushes the tag `v1.4.0` ([`docs/release.md`](docs/release.md)). The task history is in [`docs/backlog.md`](docs/backlog.md). Security
reports: [`SECURITY.md`](SECURITY.md); contributing: [`CONTRIBUTING.md`](CONTRIBUTING.md);
coding agents: [`AGENTS.md`](AGENTS.md).

- Spec: [xitekit-spec](https://github.com/xitedev/xitekit-spec) `1.11.0`, pinned in
  [`spec.lock`](spec.lock) to commit `1a4e96f` and vendored under `spec/` (tests only). Refresh
  with `scripts/sync-spec.sh`, check with `scripts/check-spec.sh`.
- Renderer: [xitekit-vue](https://github.com/xitedev/xitekit-vue) (`@xitedev/xitekit` on npm).
- Requirements: PHP 8.5, Laravel 13, `inertiajs/inertia-laravel` 3, the `intl` and `mbstring`
  extensions.

## Conformance

The package **runs the cases** of the spec it pins (`docs/case-dsl.md` of the spec, "Runner
profile"): the cases under `fixtures/access/` with every actor they list, on SQLite,
PostgreSQL and MySQL, never skipped (`tests/Feature/Cases`, `docs/ci.md` "Database matrix").
Agents: [`docs/agents/`](docs/agents/), with a contract map from every spec decision to code
and tests.

| xitekit-php | Spec | Conforms to |
|-------------|------|-------------|
| `1.0.0` | `1.6.0` | every access case; SQLite in the gate, PostgreSQL 16 and MySQL 8.0 run by hand |
| `1.0.1` | `1.6.0` | as `1.0.0`; `brick/math` `^0.14.4 \|\| ^1.0` |
| `1.1.0` | `1.7.0` | every access case (62, `table-export` and `table-views` added); SQLite in the gate, PostgreSQL 16 and MySQL 8.0 run by hand |
| `1.2.0` | `1.7.0` | as `1.1.0` (the same 62 access cases); plus the MCP server with OAuth 2.1 (D241–D243), covered by the denial tests in `tests/Feature/Adapter/Mcp` and `tests/Unit/Core/Mcp` |
| `1.3.0` | `1.9.0` | every access case (63, `change-log` added); SQLite in the gate, PostgreSQL 16 and MySQL 8.0 run by hand; plus the development MCP server (D248) and the change log (D249) |
| `1.4.0` | `1.11.0` | every access case (63, same as 1.3.0); SQLite in the gate, PostgreSQL 16 and MySQL 8.0 run by hand; plus mandatory command icons (D251), own events (D250) and date locale (D252) |

## Compatibility

xitekit-php versions by compatibility with the spec (the table above), not by laravel-rust; so
does `@xitedev/xitekit`. Only xitekit-rs ties its minor to laravel-rust (its
`docs/compatibility.md`, "Version policy"). The xitekit packages by spec version, as of
2026-12-27:

| Spec | xitekit-rs | `@xitedev/xitekit` (vue) | xitekit-php |
|------|------------|--------------------------|-------------|
| `1.0.0` | `1.0.0`, `1.1.0` | `1.0.0`, `1.0.1` | — |
| `1.1.0` | `1.2.0` | `1.1.0`, `1.2.2` | — |
| `1.2.0` | `1.3.0` | — | — |
| `1.3.0` | `1.4.0` | — | — |
| `1.4.0` | `1.5.0` | `1.3.0` | — |
| `1.5.0` | `1.6.0`, `1.6.1` | `1.4.0` | — |
| `1.6.0` | `1.6.2`, `1.6.3`, `1.7.0` | `1.5.0` | `1.0.0`, `1.0.1` |
| `1.7.0` | `1.7.1` | `1.6.0` | `1.1.0`, `1.2.0` |
| `1.8.0` | — | — | — |
| `1.9.0` | `1.7.3`, `1.8.0`, `1.8.1`, `1.8.2` | `1.7.0`, `1.7.1` | `1.3.0` |
| `1.10.0` | `1.8.3`, `1.9.0` | — | — |
| `1.11.0` | — | — | `1.4.0` |

## Layout

| Path | What |
|------|------|
| `src/Core` | Wire types and builders, framework-free |
| `src/Laravel` | The Laravel adapter: service provider, middleware, endpoints, auth flows |
| `src/Testing` | The case runner and test helpers |
| `workbench/` | The test application (orchestra/testbench) |
| `spec/` | The vendored spec (not in the Composer package) |

## Auth flows

`Login`, `PasswordReset`, `SignUps` and `PasswordChange` in `src/Laravel` serve the auth presets
behind `FormValues` and `PageForm::at(...)`. Put Laravel's `auth.session` (`AuthenticateSession`)
on every signed-in route group: a password change or reset ends the actor's other sessions
through it, and `PasswordChange` refuses to run on a route without it. Publish the sign-up table
with `php artisan vendor:publish --tag=xitekit-migrations`; set `app.url` to the application's
origin, which mail links use. Pass mail senders that queue.

Two-factor (D76): bind one `TwoFactor` (over `DatabaseTwoFactorStore`, whose tables come with the
same migrations) as a container singleton, hand it to `Login::twoFactor()`, serve its challenge
page and submit (the submit behind `NoStore`), and put `TwoFactorGuard` after `auth` on every
signed-in route. The settings page (`settingsPage`) and `POST /_xk/profile/two-factor/{action}`
(`action`) go on signed-in routes too; `requiredFor()` names the actors who must enroll, whom the
guard confines to the settings (plus `allow()`ed paths) until they do. `rememberDevice(days)`
offers remember-device on the challenge (a TOTP code only, 1 to 30 days); the built-in password
change and reset and `Auth::logoutOtherDevices()` end the remembered devices (a password change
of your own fires `Events\PasswordChanged`). The cache must be shared
and count atomically.

Phone accounts (D109, D111): extend `Phone\PhoneAccounts` over your user table (its
`accepts()` decides which numbers may get codes: check the calling code, the region is the
client's word), implement
`Phone\OtpSender` for your SMS provider (queue it; it gets the number, the code and the purpose)
and build one `PhoneAuth::make(accounts, sender, pages, countries)`. Serve `requestCode()` for the
code sign-in, sign-up and forgot forms, `verify()` on the code page (then sign in through
`TwoFactor::signIn()` or `Login`), `reset()` on the reset page and `requestChange()` /
`confirmChange()` on a signed-in, re-authenticated route, all behind `FormValues`,
`PageForm::at(...)` and `NoStore`. A phone password login checks one hash for every number and
answers `Login::FAILED` alike. The cache must be shared and count atomically.

Sign-in through a provider (D215): extend `Social\SocialAccounts` over a links table (unique
`(provider, subject)` and `(actor, provider)`), set `services.google` / `services.telegram`
(`client_id`, `client_secret`, absolute `redirect`) and bind one
`SocialAuth::make(accounts, twoFactor, '/login', '/profile/social', '/dashboard')` with
`->provider(Provider::google('/auth/google/redirect'))` as a container singleton. Serve
`start()` and `callback()` on `web` routes, `settingsForm()` and `action()` on signed-in ones,
and add `...$social->providers()` to the login form. The session cookie must be `SameSite=Lax`;
the cache keeps Telegram's signing keys, so no other tenant may write to it.

Idle sessions (D161, D244): set `xitekit.idle.minutes`; refreshed widget URLs go in
`passive_paths`. For the renderer's warning, share `->idleSession(IdleTimeout::sessionSettings())`
(15 minutes to 24 hours; `warn_seconds` sets the lead) and route `GET` and `POST /_xk/session`
to `SessionEndpoint::status` and `keepAlive` in the `web` group. Turning the window on signs
out every open session at its next background request.

MCP server (D241–D243): set `xitekit.mcp.path`, implement `Mcp\McpApp` (extend
`McpAppDefaults`) with your tools and hooks, bind one `McpServer` and register
`McpServer::routes()` and `oauthRoutes()` outside the `web` group, `consentRoutes()` and
`profileRoutes()` inside it behind the actor's `auth` guard, `auth.session` and `TwoFactorGuard`. Agents sign in with OAuth 2.1
(client metadata documents, PKCE, consent, rotating refresh tokens) or use personal tokens; see
[docs/guide/mcp.md](docs/guide/mcp.md).

Development MCP server for coding agents (D248): bind a `DevMcpApp` with your pages and users,
and register `php artisan xitekit:mcp` with the agent with `XITEKIT_DEV_MCP=true` in a `local`
or `testing` environment. It reads the installed docs, lists pages, and runs a page as a user in
rolled-back transactions with everything outbound faked; see
[docs/guide/coding-agents.md](docs/guide/coding-agents.md).

Typed column names (XIT-568): every builder takes a name as text or as a case of a
string-backed enum. `php artisan xitekit:columns App\\Models\\Product` writes `ProductColumn`
from the table, so `Column::text(ProductColumn::Name)` gets IDE completion and rename refactoring;
`xitekit:columns --all --check` in a test fails when an enum falls behind a migration; see
[docs/guide/typed-columns.md](docs/guide/typed-columns.md).

## Scope and non-goals

xitekit is a toolkit for building admin and cabinet interfaces; products are built on it. It
provides the wire contract, builders, the Inertia glue, security primitives and generic auth
flows. It never contains product domain logic, product data, delivery channels or integrations
with outside services: those stay in the application.

License: MIT.
