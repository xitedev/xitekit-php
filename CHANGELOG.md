# Changelog

All notable changes to this package. Format: [Keep a Changelog](https://keepachangelog.com/);
versions follow [Semantic Versioning](https://semver.org/) and map to a spec 1.x minor in the
README.

## [Unreleased]

## [1.4.0] - 2026-12-27

Conforms to xitekit-spec 1.11.0 (pinned at `1a4e96f`): every one of its 63 access cases runs
(same set as 1.3.0). Additive for 1.3.0 code except that every command an app builds must name
its icon (D251, XIT-591). Adds own events, notes, named logs and an entry reach (D250) and a
formatting locale with numeric dates (D252).

- D250: `ChangeLog::record()` writes an application's own event (`published`, `price_checked`)
  with the sides it has, or a note with none (`attribute_changes` `{}`); names outside
  `ownEvent` are refused. `#[ChangeLogged(log:)]` sends rows to that log. The reader declares
  `event()`, `log()` and `reach()`: own-event titles on the list, entry and history; named logs
  compared byte for byte (a `log` filter after `type` when two or more); an entry reach on
  activity-table columns, fail-closed. A note is visible to anyone who may read the record; an
  own event that stores a side or `secretChanged` follows update visibility. The entry page of a
  note has the `entry` block only; a change is sent as `event: updated` so 1.9.0 renderers read it.
- D251 (XIT-591): every command an app builds names its icon. `Table`, `Detail` and `Dashboard`
  `toArray()` throw `InvalidPayload` for a `Command` without `->icon(..)`, also when its gate hides
  it, so the gap shows in tests; `Command::toWire()` refuses it too. `Command::problem()` reports it. A command rebuilt from a received
  payload (conformance cases) sets its icon through the internal `iconFromPayload()` and is exempt.
  Behaviour to adopt: add `->icon(..)` to every command before upgrading. The wire stays the same.
- D252: `DatetimeSettings::locale()` (`uk`, `en-GB`; never from a request parameter) and
  `DateStyle::Numeric`. Absent locale: `xk.locale`. The renderer formats; instants stay UTC on the
  wire.

## [1.3.0] - 2026-12-21

Conforms to xitekit-spec 1.9.0 (pinned at `952394d`): every one of its 63 access cases runs
(`change-log` added). Additive: nothing changes for 1.2.0 code. Adds the change log (D249,
XIT-575), typed column references (XIT-571) and the development MCP server for coding agents
(D248, XIT-567, below).

- D249 (XIT-575 part a): `Core\Detail\ChangesBlock` (`ChangeEvent`, `ChangeItem::shown`/`masked`):
  a `created` entry sends no `old`, a `deleted` one no `new`, at most 200 items with unique names,
  and a shown value of a secret name is refused. `Core\ChangeLog\ChangeLog`: the spec's secret
  name rule (`secret()`, the `changeLogSecret` vectors), the display text of a stored value
  (`text()`, cut to 999 code points and `…`), compact canonical JSON (`json()`) and
  `withoutSecrets()`. `Lint` reports a changed field listed twice.
- D249 (XIT-575 part b): the writer. `Laravel\Spatie\HasChangeLog` with `#[ChangeLogged(subject:,
  secret:, json:, ignore:, scope:)]` writes one spatie/laravel-activitylog v5 row per create,
  update and delete inside a transaction (`save()` and `delete()` open one): secrets (by name,
  hidden, encrypted and `hashed` casts, declared) only as names in `properties.xitekit.secretChanged`, undeclared non-scalars
  left out, an update with nothing logged writes nothing, the morph name is required and must be
  in the morph map, spatie's buffer is refused. `ChangeLog::record()` logs writes that bypass the
  model. `Core\ChangeLog\Origin` and `Laravel\ChangeLog\Origins`: `ui` (page routes and
  `/_xk/` calls), `api` (`xitekit.change-log-origin:api`), `mcp` (with the token's user as the
  causer), `console`, `queue` (the dispatcher's origin carried in the job, sealed with the app
  key), `system`. Guide:
  `docs/guide/change-log.md`. spatie/laravel-activitylog is a suggestion, not a requirement.
- D249 (XIT-575 part c): the reader. `Laravel\ChangeLog\ChangeLogReader` (`index()`: the list
  page and its plain-JSON data call; `show()`: the entry page; `history()`: a loader for the
  `activity` block of a record page, `historyHref()`), `ChangeLogSubject` (`make()`, or `model()`
  from a `HasChangeLog` model), `ChangeLogField` (`see`, `sensitive`, `alwaysMasked`, `secret`),
  `ChangeLogCausers` and `Reach`. Every read rule runs in SQL before paging and counting; no reach
  is no record; every answer is `no-store`, refusals bare. The case runner compares the change
  log's list page (subject `changeLog`), and `access/change-log` is green.

- XIT-571 (typed column references, XIT-568; no spec change): every name parameter of the
  builders (`Column`, `Filter`, `Field` constructors, `sortable`, `filterable`, `dependsOn`,
  `dependsOnSensitive`, `resetOnChange`, `Table::sort`, `sortableRowsBy`, `Search`, `SearchRelation`,
  `Row::cell`, `Cell::quickFilter`, `Decoration::quickFilter`, `FormStep::of`, `Form::value`,
  `withoutField`, `rulesClient`, `DetailItem::make`, `ChangeItem`, the change-log reader) takes
  `string|BackedEnum`; an int-backed case is refused. `php artisan xitekit:columns` writes a
  string-backed enum per model table under `xitekit.columns.path` (`--all`, `--check` fails on
  drift, `--force` keeps `#[Virtual]` cases). Guide: `docs/guide/typed-columns.md`.

Spec 1.8.0 (`98aede8`) brought the development MCP server for coding agents
(D248, XIT-567). It is off unless `XITEKIT_DEV_MCP=true` and `APP_ENV` is `local` or `testing`;
nothing changes for existing applications.

- D248 (XIT-567 part a): `php artisan xitekit:mcp` serves MCP over stdio with the spec's tool list
  word for word. `search-docs` and `read-doc` read the spec docs, this package's docs and, when
  installed, the renderer's `docs.json`; `list-pages` lists what the application's `DevMcpApp`
  declares. `Core\DevMcp\DevSchema` (redaction) and `Core\DevMcp\Docs` pass the spec vectors.
- D248 (XIT-567 part b): `describe-page` and `page-schema` run the real GET handler through the
  HTTP kernel as the `as` user (`DevMcpApp::actAs()`), with every database connection inside two
  nested transactions that are rolled back, cache and session on the `array` stores, and mail,
  notifications, queues, jobs, broadcasts, processes and the HTTP client faked (a request that
  would leave fails the page). The route must be a listed page that the router dispatches to that
  page's own route, or a GET route under `/_xk/`. A page that ends the server's transaction is
  reported. `Core\DevMcp\Describe` lists the declared elements from the builders the handler
  rendered (`Page::builder()`, `Gate::ability()` and the `declared*()` accessors are new).
- D248 (XIT-567 part c): `doctor` reports `renderer.missing`, `spec.version-mismatch`,
  `config.session-cookie`, `config.trusted-proxies` and, with `as`, `page.failed`,
  `page.invalid`, `page.rule`, `config.csp`, `command.no-ability` and `export.open-to-viewers`.
  A page run now signs the user in as a real login (the login listeners run, the request carries
  the session cookie). `Testing\Cases\DevMcpCases` replays every access case through
  `page-schema` (item 6 (a)). Guide: `docs/guide/coding-agents.md`.

## [1.2.0] - 2026-12-20

Conforms to xitekit-spec 1.7.0 (pinned at `9018021`), as 1.1.0 does, and adds its MCP server with
OAuth 2.1 (D241–D243), ported from xitekit-rs `xitekit-mcp`. Nothing changes for 1.1.0 code:
MCP stays off until `xitekit.mcp.path` is set, and the `auth.consent` and `profile.mcp` presets,
refused before, now build. To turn MCP on, publish and run the new migration (the
`xitekit-migrations` tag adds the `xk_mcp_*` tables) and follow `docs/guide/mcp.md`.

- D241, D242 (XIT-562 part a): `AuthForms::consent()` and `AuthForms::profileMcp()` build the
  `auth.consent` and `profile.mcp` pages from `ConsentState` and `McpState` (`McpClient`,
  `McpToken`, `McpConnection`, `LevelDays`, `McpLimits`); `ConsentResponse` and `McpResponse`
  are their answers (the secret shown once, never serialized or dumped). They were refused
  before.
- D243 (part a): `Core\Mcp`, the framework-free MCP tool kit ported from xitekit-rs
  `xitekit-mcp`: levels `read` ⊂ `write` ⊂ `full` (`McpLevel`, `McpMaxLevel`), prefixed
  256-bit token secrets kept as SHA-256 (`TokenSecret`, `TokenKind`), tools with typed
  arguments (`Tool`, `Args`), the write guards (dry run, idempotency keys, confirm and reason,
  sealed single-use confirm tokens bound to the principal, the arguments and the preview), the
  registry's decision (run, step up, or unknown for unpermitted, above-cap and unknown tools;
  account-security tools only by name and two-step) and audit redaction (`Redact`).
- D243 (part b): `Core\Mcp\OAuth`, the framework-free OAuth 2.1 checks ported from xitekit-rs
  `xitekit-mcp::oauth`: strict form parameters (`Params`), PKCE S256 (`Pkce`), canonical resources
  and the redirect URI profile (`Uri`, `Redirect`, `Ip`), Client ID Metadata Documents
  (`ClientDocument`), the discovery documents without a registration endpoint (`Metadata`), the
  two-stage authorization request (`Authorize`; stage 2 takes a `MatchedRedirect`, so it cannot
  run before the redirect URI matched a registered one; redirect URIs whose text and parsed host
  differ are refused), client authentication, token and revocation requests
  (`ClientCredentials`, `TokenRequest`) and the token answer (`TokenResponse`); parameters,
  credentials and tokens are held in `Secret`.
- D243 (part c): the MCP server on Laravel. The package migration adds the `xk_mcp_*` tables
  (owners, principals and keys matched by SHA-256 keys, times in Unix seconds). `McpTokens`:
  personal tokens (create, re-level with compare-and-set and secret rotation on a raise,
  revoke), `revokeAll()` for the actor's lifecycle, the bearer check of personal and OAuth
  access tokens (live grant, enabled client, our resource), use tracking and `prune()`
  (`xitekit:mcp:prune`, hourly). `McpGuards`: idempotency keys, sealed confirm tokens and spent
  nonces. `McpServer`: a stateless JSON-RPC transport without SDK (`initialize`, `ping`,
  `tools/list`, `tools/call`, notifications `202`; protocol versions 2024-11-05 to 2025-11-25),
  header-only bearer authentication before the body, `Origin` allowlist, `401` challenges naming
  the protected resource metadata, `403 insufficient_scope` step-up, request, call and
  concurrency budgets, throttled refused tokens per address, and the redacted call audit
  (`McpApp`, `McpAppDefaults`). `RefuseMcpTokens` (global, installed by
  `XitekitServiceProvider::middleware()`) answers `401` when an MCP token reaches any other route
  (any Authorization scheme, the query, or a top-level `api_token`/`access_token`/`token`
  input). The endpoint is `xitekit.mcp.path` (default `null`: MCP off, every MCP token refused);
  `McpServer::routes()` registers it and the server refuses an MCP URL with another path, and
  an `array` or `null` cache store outside tests.
- D243 (part d1): OAuth clients. `McpClients` fetches a client metadata document only after
  sign-in (port 443 to an address `McpApp::resolve()` gave, every address public unicast, the
  connection pinned to the first, no proxy, no redirects, 3 seconds, 16 KiB, `Accept:
  application/json`), stores it for its cache life and keeps a disabled client disabled without
  fetching it again; pre-registered clients (`xitekit:mcp:client:create`, `--confidential` prints
  the secret once; `xitekit:mcp:client:disable`) get ids `xkclient_…` and a secret stored as its
  SHA-256 only. No dynamic registration.
- D243 (part d2): the authorization server's back channel. `McpServer::oauthRoutes()` registers
  the RFC 8414 and RFC 9728 documents (CORS-open, cached an hour), `POST /oauth/token` and
  `POST /oauth/revoke` under `xitekit.mcp.oauth_path` (default: the MCP path without `/mcp`,
  checked against the issuer). `McpOAuth`: the `authorization_code` grant (the code spent on the
  first try; a replay ends the grant; PKCE S256, exact redirect, our resource, the actor's cap
  read live) and the `refresh_token` grant (rotation; the same pair again for the client's own
  retry within 30 seconds, otherwise reuse or another client's use ends the grant; a refresh
  narrows the scope, never widens it), RFC 7009 revocation of the calling client's grant only,
  one answer for every client authentication failure, 30 refused requests a minute per address.
  `McpGrants`: approval with a single-use 60-second code, at most 20 grants per actor, level
  changes compared and set, revocation. New hooks `grantDays()`, `refreshDays()`, `notify()`
  (`McpEvent`) and `oauthAudit()` (`OAuthAudit`). `RefuseMcpTokens` lets an MCP token reach only the
  body of a `POST` to the registered revocation endpoint; `oauthRoutes()` refuses a token or
  revocation path another route (Passport) already holds. Route actions live on `McpRoutes`
  (no dependencies, cacheable) and answer `404` when no `McpServer` is bound.
- D241, D243 (part d3): the authorization server's front channel. `McpServer::consentRoutes()`
  (inside the app's `web` + `auth` group) registers `GET /oauth/authorize`, the consent page at
  `McpApp::consentUrl()` and its decision `POST /_xk/auth/consent` (`McpConsent`). Until the
  redirect URI is trusted (a known, enabled client that registered it exactly, on a host
  `redirectHosts()` allows) every refusal is a `400` page; later ones go back to the agent with
  `error`, `state` and `iss`. A checked request is stored for 10 minutes, bound to the actor and
  a random value of the login session (5 pending per session); the page and the decision are
  `no-store` and `no-referrer`, the page `X-Frame-Options: DENY`. `403` while impersonated or
  without MCP access (before any metadata fetch), 20 authorizations a minute per actor. Approving
  `write` or `full` re-authenticates (`McpReauthentication`: a fresh two-factor code for an
  enrolled actor, through the new `TwoFactor::codeReauthentication()`; else the password, in the
  throttle bucket of `PasswordChange`; else a sign-in within 5 minutes, without which such an
  actor approves `read` only); a refusal leaves the request unspent. With a `TwoFactor` bound, a
  session of an enrolled actor that has not passed its factor is refused. A new login session
  never inherits pending requests (`McpConsent::endLogin()` on login and logout). The page gets
  `Content-Security-Policy: frame-ancestors 'none'` next to any other policy
  (`SecurityHeaders::DENY_FRAMING`). `McpGrants::approve()` counts and inserts under a per-actor
  cache lock, so parallel approvals never pass the 20-grant limit. A client from a metadata document is shown verified only when its
  document host and `https` redirect host are both `trustedClientHosts()`. New hooks
  `impersonated()` and `account()` (required), `consentUrl()`, `trustedClientHosts()`,
  `redirectHosts()` and `signedInAt()`.
- D242, D243 (part e): `McpProfile` serves `profile.mcp`: the state (tokens, connected agents
  with the consent page's verified rule, the cap, limits, the re-authentication kind), the page
  or the form to embed, and the actions `POST /_xk/profile/mcp/{path}` (`McpServer::profileRoutes()`):
  create (checked before re-authenticating, the secret shown once), change the level (compare
  and set; a raise re-authenticates and rotates the secret), revoke, and the same for
  connections (audited, the actor notified of raises). `403` while impersonated, for an action
  the cap does not offer, or for a session that has not passed two-factor; the bare `404` for an
  unknown path or another actor's id; every answer `no-store`. A connection whose client cannot
  be shown is listed as an unknown app that can only be revoked. The package now ends every MCP
  token and grant on `PasswordChanged` and `PasswordReset`, and before `TwoFactor` turns
  two-factor off (`McpServer::revokeAll()`; `revokeAllOrFail()` retries once, then fails the
  request, and two-factor stays on). A token whose name cannot be shown is listed unnamed and
  revoke-only. New hooks `limits()` and
  `owns()` (required: a user of another model with the same id is never the MCP actor; consent
  and profile answer `403` for it). Guide: `docs/guide/mcp.md`.

## [1.1.0] - 2026-12-20

Conforms to xitekit-spec 1.7.0 (pinned at `9018021`): every one of its 62 access cases runs
with every actor it lists, on SQLite, PostgreSQL and MySQL.

- D247: `TableQuery::order()` gives the full row order (the
  sort keys with NULLs last in both directions, or first for `Column::sortNullsFirst()`, then
  the resource key), `OrderKey::sql()` writes it per database and `Laravel\TableOrder` applies
  it to a query on PostgreSQL, MySQL, MariaDB and SQLite (a sort key may map to a column
  name or an `Expression`); `Search::foldAccents()` with `Text::foldAccents()` folds the
  accents of Latin letters only, and `TableOrder::registerSqliteFold()` adds `xk_fold` on
  SQLite. `Lint` refuses a view state over 4096 bytes (D246).
- D245 table export: `Table::export(TableExport::of(ExportFormat::Csv, ExportFormat::Xlsx))`
  with its own ability (`can()`, or `openToTableViewers()` said out loud), `maxRows`,
  `delimiter` and `filename`; `Column::sensitiveMask()` gives a sensitive column the mask
  every file carries, for every actor. `Laravel\Export::request()` runs the refusals of item 3
  in order (`400`, `404`, `403`, `400` format, `429` per actor, `422` query), each JSON with
  exactly `Cache-Control: no-store`; `ExportRequest` checks `maxRows` (`422` under `export`),
  writes the file (`Core\Table\ExportFile`: CSV with the BOM, CRLF and the formula guard, XLSX
  with string cells only and no formulas) and answers it with `Content-Disposition`,
  `no-store` and `nosniff`, plus an audit record. The case runner reads `export` steps cell
  by cell and scans the decoded file for leaks. The protocol header refusal (`400`) is
  `no-store` too.
- D246 saved views: `Table::views(TableViews::make()->max(n)->defaultState($stored))`;
  `Laravel\Views::answer()` serves `{endpoint}/views` and `{endpoint}/views/{id}` (list,
  save, read, update, delete; bare `400`/`404`/`405`, `422` under `name` or `state`, every
  answer exactly `no-store`), bound to a `ViewOwner` (user type, id and tenant) through a
  `ViewStore`; `DatabaseViewStore` with the new migration
  `xitekit_table_views` (publish it with the `xitekit-migrations` tag): hashed user, tenant
  and table keys, a unique slot per view so parallel saves never pass `max`, database errors
  rethrown without their bindings, and `forgetUser()`, `forget()`, `forgetTenant()`,
  `forgetTable()` for item 7. `ViewState::reduce()`
  keeps only the pairs valid for the actor at save time and on every answer, listing the
  dropped ones in `meta.ignored`. The case runner knows `reissue`.

## [1.0.1] - 2026-12-18

- `brick/math` `^0.14.4|^1.0` is supported, so a fresh Laravel 13, which locks
  `brick/math` 1.0.0, installs `xitedev/xitekit` without `-W`.
  `BigDecimal::toString()` (added in 0.14.8) is replaced by the `(string)` cast, so
  `brick/math` 0.14.4 to 0.14.7 work too; `Currency::minorUnit()` and `Money::format()`
  satisfy the `non-negative-int` scale of `brick/math` 1.0 (PHPStan).

## [1.0.0] - 2026-12-17

First release. Conforms to xitekit-spec 1.6.0 (pinned at `b098b06`): every one of its 60
access cases runs with every actor it lists, on SQLite, PostgreSQL and MySQL. PHP 8.5,
Laravel 13, inertia-laravel 3. The MCP presets of spec 1.5.0 (`auth.consent`, `profile.mcp`,
D241–D243) are refused until a later release.

- Package work started (2026-12-13; it was deferred on 2026-12-07): Composer package
  `xitedev/xitekit` for PHP 8.5 and Laravel 13, the testbench workbench, spec 1.4.0 pinned and
  vendored, local checks (`scripts/check-all.sh`) and the task backlog (XIT-530).
- Core I (XIT-531): canonical JSON, keys, link and target rules, string validators, masks,
  safe numbers, ISO 4217 money on exact decimals, phone wire values, and the schema test harness
  over every unit fixture of the spec. Requires `brick/math`.
- Core II part 1 (XIT-532): `Core\Lint\Lint`, the payload rules beyond JSON Schema, for every
  payload kind; the spec's `i18n/` dictionaries are vendored.
- Core II part 2 (XIT-532): table builders (`Core\Table`), permission gates (`Core\Access`),
  `Secret` and secret-name refusals, form refs, confirmations, breadcrumbs, select options.
- Core II part 3a (XIT-532): the table query (`TableQuery`, D35–D48, D120 `include=`, widget
  features), `TableMeta`, and filter defaults checked against their filter (D36, D68).
- Core II part 3b (XIT-532): table data (`TableData`, `Row`, `Cell`), `Table::visibleData()`,
  row confirmations (D96), related links (D90), `included` (D120), selection and reorder
  requests.
- Core III part 1 (XIT-533): form builders (`Core\Form`): every field type with per-type keys,
  groups and repeaters (D121, D122), wizard steps (D123), client rules (D84), `Form::toArray()`
  that leaves gated fields out with their values and references, refuses secret-looking values,
  pre-filled passwords and raw masked values; `ValidationError`, `SaveResponse` with a created
  secret shown once (D160), `Media`.
- Core III part 2 (XIT-533): form call readers: `OptionsRequest`/`OptionsResponse` (D42, D58,
  D94; dependency values only from inputs the actor sees), `ResolveRequest` with
  `ResolveDependent`/`ResolveResponse` (D25, D114), `ValidateRequest`/`ValidateResponse`,
  `GenerateRequest`/`GenerateResponse` (D81), `LoadRequest` (`key`, `fill[]`), translatable
  values (`Translations`, D71), `Field::stringList()` (D60), `Form::optionsField()`,
  `Form::uploadField()`, `Table::optionsFilter()`.
- Core III part 3 (XIT-533): uploads (D69, D128): token, file name and type rules,
  `UploadResponse` (token redacted from dumps), `Upload::sentFiles()` reading kept ids as the
  field's own stored keys and new tokens with one 422 key per item; bulk command parameter
  forms (`Command::fields()`, no group, repeater or upload; gated fields left out; D51, D112
  refusals, also of a dependency on a one-time-code input, stricter than the reference; D87
  default confirmation only without a form). `Field` copies own their gate.
- Core IV part 1 (XIT-534): chart data (`Core\Chart`, D78, D108, D228): `ChartData`
  (categories, time axes, parts, waterfall, scatter, gauge), `TimeAxis` buckets, `ValueFormat`,
  `ChartWidgetResponse` checked against the widget's kind and axis.
- Core IV part 2 (XIT-534): dashboards (`Core\Dashboard`): `Dashboard` with page commands
  (D100), stat widgets with number, money and typed values (D19, D55, D64), lazy stats (D56,
  D110), table widgets with opt-in features (D72, D112), chart widgets (D78), list and progress
  widgets (D119); the lazy answers `StatContent`, `TableWidgetResponse`, `ListWidgetResponse`
  and `ProgressReading`; gated widgets, list rows and table columns are left out. `Core\Badge`.
- Core IV part 3 (XIT-534): detail pages (`Core\Detail`, D54, D77, D228): `Detail` with
  status, meta, sections and widgets or typed blocks (fields, stat, table and chart widgets,
  media, activity with older pages, component, flow), never both; `ActivityPage` and its cursor;
  `Detail::buttonCall()` and `Detail::revealableItem()` for calls; gated items, sections,
  blocks, entries and flow nodes are left out with their edges and empty lanes; secret-looking
  item names and component prop keys are refused.
- Core IV part 4a (XIT-534): app chrome (`Core\Layout`): `Menu` with items, groups and
  dividers (D30; gated entries and empty groups left out, `activate()`/`activatePrefix()`),
  `UserMenu` (D86), `Layout` with brand, version (D89) and topbar, `forAuth()`/`withKind()`,
  `PageChrome` with breadcrumbs, back and a tab bar of 2 to 12 visible tabs (D85), `LayoutSlot`.
- Core IV part 4b (XIT-534): document head (`Head`, D125) with `DocumentTitle` (the title chain
  of the renderer, checked on the spec's title vectors); `SharedProps` (`xk`) that sends the user
  menu, palette and brand version only to a signed-in actor on an app page and refuses
  `robots: index` off guest pages, with `SharedUser`, `DatetimeSettings` (D88) and i18n
  override checks; the command palette (`Core\Palette`, D79, D148): settings, request reader,
  results, modules and answers; notifications (`Core\Notifications`): toasts, settings with
  private channel names (D82, D137), the inbox page with menu badges limited to the actor's
  menu (D75) and the page reader (D156); error page props (`Core\ErrorPage\ErrorProps`, D127)
  with generic texts; `ClientAction`.
- Core IV part 5 (XIT-534): auth and profile presets (§8.6): `Form::preset()` with
  `FormPreset`, `links()`, `providers()` (D215), `twoFactor()` (D76), `social()` (D215),
  `withoutRemember()`, `rememberDevice()`, and the preset rules (page form under
  `/_xk/auth|profile/`, `autocomplete` on email and password inputs, D29 labels, D112
  two-factor inputs, one-time codes never echoed, state only on its own preset with a
  re-authentication input); `Core\Auth\AuthForms` builds every preset of the spec fixtures
  (email and phone flows, D109); `AuthLinks`, `AuthResponse`, `AuthProvider`, `TwoFactorState`,
  `TwoFactorResponse` (setup and recovery codes, redacted from dumps), `RecoveryCodes`,
  `SocialProvider`, `SocialState`, `SocialResponse`. Generate calls on `auth.*` forms answer 404
  (D81).
- Case runner core part 6a (XIT-534), `Xite\Xitekit\Testing\Cases`: the cookie rules of
  `docs/fixtures.md` (`Cookies::strictProblems` D135, `twinNames` D174,
  `rememberDeviceProblems` D138) over `SetCookie`, the strict CSP rule (`Csp::strictProblems`,
  D133), D126 placeholders (`Placeholders`: one-pass fill, URL encoding, whole-value types,
  page links outside `/_xk/`, `queryFrom` D134, `as`-step captures D151), the cookie `Jar`
  (restart, D161 idle sessions), submitted secrets, and the case file checks
  (`CaseFiles`, `CaseChecks`, D139: closed schemas, actors, step alignment). Every vector of
  `fixtures/cookies` and `fixtures/csp` runs as a test; every access case passes the file checks.
- Case runner core part 6b (XIT-534): `Answer`; the `leaks` scan (`Leaks`: body without
  `meta.ignored`, every header with policy names and CSP nonces left out, JSON, HTML-entity and
  percent decoded forms, 7-digit runs of number needles); read-twin wire comparison (`Wire`,
  D156, D159 request ids and CSP nonces, repeated request ids); body comparison with the
  runner's leniencies (`Bodies`: `ignore` pointers, table defaults, Inertia page keys, D101,
  D102) and `effects.db` rows (`Effects`, D104, D142) over `JsonValue` (serde-like equality).
- Adapter base part a (XIT-535): `XitekitServiceProvider` with `config/xitekit.php` and
  `XitekitServiceProvider::middleware()`; `SecurityHeaders` (strict CSP with a fresh nonce per
  response, shared with Vite; HSTS, frame, referrer, permissions and cache defaults that keep a
  handler's header or, in strengthen mode, raise it; exact `no-store` on child calls; static
  file cache), `RequireXitekitHeader` (both first in the global stack; 400 under the protocol prefix without `X-Xitekit: 1` or
  Inertia, raw and decoded paths), `SessionBeforeCsrf` (401 for a guest JSON call before the
  CSRF check, 419 otherwise), `IgnoreErrorBag`, `Untrusted::file` (D74) and `Client`.
  Settings fail at start-up: a CSP that is not strict (D133) or has no `{nonce}`, unknown keys,
  a guest prefix outside the protocol prefix, a bad `xitekit.guard`; outside the console the
  provider refuses to serve when the middleware was not installed (`xitekit.check_install`).
  `Csp` and `Unicode` moved from `Testing\Cases` to `Core\Http`. `docs/laravel-gaps.md` lists
  where Laravel differs from the spec and how the adapter covers it.
- Adapter base part b (XIT-535): `Core\Page` (the `Xitekit` page props: `schema`, `data` on
  table pages only, `xk` with the page's layout kind (D18), chrome and head (D125), `errors`
  without the keys of inputs the actor is not sent, partial reloads of `data`/`errors`, D33).
  `Pages::render()` sends exactly those props (shared props of the app's Inertia setup left
  out, history encrypted), `Pages::shareUsing()` names the shared props, and
  `HandleXitekitRequests` (the `web` group's Inertia middleware) shares only `xk` and
  `errors`. `FormValues` (save bodies, lock kept under `_xk_lock`); `PageForm` (D20, D22:
  `303` for Inertia, `{redirect}` or `saveResponse` for JSON, off-site and self redirects
  refused) with `PageFormAnswers` (errors flashed without input, one message per key; rate
  limits `303` back with the message or `429 {"message": "Too Many Attempts."}` with
  `Retry-After`, also for plain-JSON calls, D26, D27, D50). Preset password inputs inside
  `values` are never trimmed nor flashed (`values` is never flashed back);
  `XitekitServiceProvider::keepUntrimmed()` adds other forms'. `PageForm` runs inside the
  Inertia middleware and checks Inertia's own `409` redirects too.
- Adapter base part c (XIT-535): error pages (`ErrorPages`, D127): a page `GET` that fails
  answers the `XitekitError` page with a generic message, `retryAfter` on `429`/`503` and an
  optional reference, never the exception text; JSON error bodies keep only `message` (and
  `errors` on `422`), without debug output. The document head (`@xitekitHead`, D125): title
  with its default, description, theme colours, robots and Open Graph on indexed guest pages.
  `RobotsTag` (global, second): `X-Robots-Tag: noindex, nofollow` under the protocol prefix,
  on redirects and errors and on `app`/`auth` pages (D163), and `404` for a xitekit page whose
  `url` is not a `localHref`; `HandleXitekitRequests` percent-encodes the page `url`.
  `IdleTimeout` (`xitekit.idle`, D161): the idle-session window, never moved by
  `passive_paths` or `xitekit.passive` routes; an ended session redirects page visits to the
  login page with `Clear-Site-Data: "cache"` and answers JSON calls `401`.
  `Pages::intended()` returns a remembered page only when it is same-origin.
- Adapter base part d1 (XIT-535): the resource case runner (`Testing\Cases\ResourceCases`,
  `ResourceCase`, `CaseActor`, the `ResourceBackend` contract, `Requests` through the HTTP
  kernel, `Steps`): `at`, `restart`, `anonymous`, `csrf`, `jarFrom` after a sign-out, status,
  `statusIn`, `location`, exact and patterned headers, strict CSP, documents, `bodyValues`,
  schemas and bodies, leak scans and fresh CSP nonces; keys it does not check yet break the
  case. `access/page-form-errors` and `access/rate-limited-submit` pass on the workbench.
  Redirects go out without a body. `PageForm` also checks the `Location` of a `201`, which
  Inertia turns into its own `409` when it has a fragment, and an empty Inertia answer of a
  page form goes to the form's page instead of Inertia's `Redirect::back()`.
- Adapter base part d2 (XIT-535): the runner checks dashboard cases (the `404`s of URLs that
  differ only in their last segment answer the same bytes, D95/D99; request ids never repeat
  across compared answers, D159). `Laravel\Answers`: `widget()` answers a lazy stat or chart
  exactly `no-store` and passive (D167, D161), `signedOut()` redirects to a same-origin page
  with `Clear-Site-Data: "cache"` and a cleared Inertia history. `access/idle-session` and
  `access/security-headers` pass on the workbench, with controls for a missing idle window, a
  hand-written widget answer that extends the session, unscoped figures, a sign-out that keeps
  the history, a missing `SecurityHeaders`, a CORS grant and a repeated request id. The
  workbench still computes the scoped figures, the table page and the sign-in itself: the
  adapter's resources, dashboards and auth flows come in PHP-6, PHP-8 and PHP-10.
- Resources and scoping part a (XIT-536): `Core\Access\Scope`, `Reached` and `Scopes` (keys from
  the client reach records only through the actor's scope, paired by key); `Laravel\Records`
  (`reach`, `reachParam`, `reachAll`, `reachPresent`, `reachSelected`: out of scope is the shared
  `404`), `BuilderScope` over a scoped Eloquent or query builder, `Tables::query()` (D48: a
  plain-JSON call gets `InvalidTableQuery`, a `422` with `filter.*` keys; a visit or document
  gets the query with the invalid filters dropped), `Calls::selection()` and `Calls::reorder()`.
  The page `url` keeps the query as the client sent it. `access/scoping`, `column-hidden`,
  `filter-invalid-422`, `table-query-rules` and `masked-sort-blocked` pass on the workbench.
- Resources and scoping part b (XIT-536): reveal (§6a.5): `Core\Table\RevealRequest`,
  `RevealResponse`, `AuditEntry`, `Table::revealableColumn()`, `Laravel\Calls::reveal()` (header,
  body, revealable column, scope: `400`, `400`, `404`, `404`) and `Laravel\Reveal::answer()`
  (writes the audit entry before the value, `no-store`, a failing audit is a `500` without the
  value). The case runner checks `effects.db` and `effects.audit` (D104, D139):
  `ResourceBackend::tableRows()` and `auditEntries()`. `access/reveal-audit`, `relation-counts`
  and `include-scope` pass on the workbench, with fault controls for each.
- Resources and scoping part c1 (XIT-536): bulk runs (§8.3.1): `Core\Table\RunRequest` (drops
  `keys`, `filter` and other extra keys), `RunId` (with its D82 channel), `RunProgress`,
  `RunStarted`, `Table::bulkAction()`; `Laravel\Calls::run()` (header `400`, unknown action
  `404`, body `400`) and `Calls::runId()`. The workbench moves rows in the actor's scope and runs
  over the stored selection only: `access/reorder-invalid`, `reorder-policy` and
  `locked-selection` pass.
- Resources and scoping part c2 (XIT-536): row and global `action` calls (D39, D40):
  `Table::buttonCall()` (`ButtonCall`, `ButtonRefusal`), `Core\Table\CommandResponse`,
  `Href::landing()` (never the `Referer`), `Laravel\Calls::button()` (document `400`, body
  `400`, `404`, `422` under `rowKey`, row through the scope `404`) and `Laravel\Button`
  (`answer`, `refuse`, `conflict`, `forbidden`, `notFound` per client). `Laravel\Runs` keeps
  bulk runs bound to the actor and the login session (at most 32, forgotten at each sign-in and
  sign-out; polls and the `private-xk.run.{id}` channel refuse everyone else, D82, D132), and
  the route middleware `xitekit.run-channels` checks the wire channel name before Laravel's
  broadcaster strips its prefix (`403` and `no-store`); `RunId::fromChannel()`. The case runner sends `as`
  steps (D151: another actor in a login session of its own, its answers never scanned for the
  running actor) and `capture` (D126: captured values of 4 or more characters are leak values
  of later answers; nothing is captured from a failed step). `access/action-per-row-policy`
  passes. Toasts of an Inertia command call are refused until the adapter flashes them (PHP-8);
  `Button` has no throttled answer yet (a `ThrottleRequestsException` on a JSON call is the
  `429` of D50).
- Forms on the server part a (XIT-537): `Core\Form\SaveRequest` (the save body and its lock,
  D66, D67: `fromJson()` strict, `read()` never failing; `conflicts()`, `valuesForRules()`,
  `valuesToWrite()` of the fields the save writes only), `Core\Form\ConflictResponse`, and
  `Laravel\Forms`: the readers of the modal load (D59; a malformed or repeated `key` is `404`,
  stricter than the reference), live validation (D70, D102), resolve (D94, D103) and generate
  (D81) that reach a sent key through the scope before anything else, and the answers
  (`validateAnswer` with exactly the asked field's errors and `no-store`, `conflict` `409` or
  the page form's `422`, `saveAnswer` with a created secret `no-store` and refused on an Inertia
  visit). `Form::modal()` without options sends no `modal` member. The workbench builds the
  modal form cases on them: form-readonly, hidden-not-saved, fill-ignores-masked,
  form-nested-scope, validate-scope and resolve-scope pass, each with its fault controls.
- Forms on the server part b (XIT-537): `Laravel\ModelOptions`, the options source over the
  actor's scoped query (D42, D58, D94, D149, D150): the base's conditions kept in one group (an
  Eloquent base through `toBase()`), its columns and order replaced; plain-identifier columns,
  secret-looking ones refused unless declared; `%token%` search over declared text columns
  (every token, any column, `ESCAPE '!'` on every driver); dependency narrowing only from
  `OptionsRequest::forField()` through `Laravel\OptionsDependency` (a missing or blank value
  answers none unless `optional()`), `dependsOnScoped()` through a parent source's scope;
  `exclude()`; order by label then value; an offset cursor capped at 5000; only typed values
  leave (safe integers or short strings), labels scrubbed of control characters; `selected()`
  labels through the scope; `Forms::optionsAnswer()`. Trees and engine hits are not ported yet.
  options-scope and generate-scope pass, with their fault controls.
- Forms on the server part c1 (XIT-537): owner-scoped forms (D95, D147): `Forms::owner()`
  reaches the owner a form endpoint names (`/_xk/form/{form}/{owner}`) through the actor's
  owner scope on every call, after the `X-Xitekit` header (`400`) and before the ability, a
  malformed id (`010`, `1e1`) `404` like an unknown one; `Forms::generateCreate()` (a sent `key`
  names nothing). The case runner sends `multipart` steps (`Testing\Cases\Multipart`, the
  synthetic files of the spec's fixtures doc) and reads every expected `effects.db` table by
  `id`. owner-form-calls passes, with its fault controls.
- Forms on the server part c2 (XIT-537): created secrets (D74, D160, D197, D213):
  `Forms::secretSave()` refuses a save of a secret-creating form from any client but plain JSON
  (`400`, before the ability and before anything is made), and `Forms::saveAnswer()` refuses a
  created secret to any client but plain JSON (`500`); `Forms::loadCreate()` reads the load of a
  create form without its `key` (`LoadRequest::withoutKey()`). The case runner captures `/secret/value`
  and checks each created secret (`Testing\Cases\CreatedSecrets`: at least 16 characters, not
  in its answer's headers, with `/model/key`, alike no earlier secret, submitted value or the
  created key), then scans every later answer for it whatever its length. created-secret
  passes, with its fault controls.
- Forms on the server part d (XIT-537): child forms (D73, D131, D153, D166, D179, D201–D205,
  D223, D224): `Laravel\ParentHandles` seals one `parent` handle per `create` / `edit` ref
  (AES-256-GCM under a key from `APP_KEY`, the signed-in actor and a per-login secret the
  provider replaces at each sign-in and sign-out; no identifier in clear), counts the depth and
  drops the refs at depth 3, and resolves `X-Xitekit-Parent` on the child's load, save and
  other calls (`resolve()`, `resolveCall()`, `ParentCheck`, `ParentContext::allowsKey()`)
  with the parent re-checked on every call; refused handles answer the bare `404`
  (`refuseLoad()`) or the save's `422` (`refuseSave()`), and `saved()` requires the model.
  The case runner sends `becomes` steps (D153) through `ResourceBackend::changeAccess()`, a
  new method every backend implements.
  child-handle and child-depth pass, with their fault controls.
- Dashboards part a (XIT-538): `TableFeatures::reorderFor()` switches a lazy table widget's
  `reorder` on only for a table that reorders by that column (D92, fail closed), and
  `Answers::tableWidget()` answers a lazy table widget exactly `no-store` (D167, not passive).
  The workbench dashboard computes embedded `count` and `sum` money stats in scope, hides every
  figure over a column the actor may not see unmasked (D78 item 8), and answers table widgets
  and their reorder endpoints (D136). dashboard-widgets and widget-reorder pass, with their
  fault controls.
- Detail pages part b1 (XIT-538): `Answers::refusal()` (`Laravel\Http\BareRefusal`) answers a
  bare 4xx: no body, no `Content-Type`, exactly `Cache-Control: no-store` (D130, D157). The
  case runner checks `detail` cases: `404`s of URLs that differ only in their last segment
  answer the same bytes, and with `detail.ability` every `403` and `404` is bare. The workbench
  detail page builds fields, media and component blocks or sections, and the header meta and
  status, from the columns the actor may see (D165, D181–D183, D185, D198, D206, D212).
  detail-blocks and detail-sections pass, with their fault controls.
- Detail pages part b2 (XIT-538): `Laravel\ActivityPaging` serves activity blocks and their
  older pages (D77, D99, D161): sealed cursors (AES-256-GCM under a key derived from `APP_KEY`,
  the actor and a per-login secret; bound to record, block and URL; `CursorLifetime` 1 to 1440
  minutes, 60 by default), at most 10 loader calls per page, hidden entries skipped, a bad or
  foreign cursor answers the end, unseen and unknown blocks answer the same bare 404, every
  answer `no-store`. `Laravel\Sealing` holds the sealing shared with parent handles; the
  per-login secret moved to the session key `xitekit.login_secret` (signing in again ends old
  handles and cursors, as before; a page render never creates the secret, so a session gets
  `older` links once a parent handle or a sign-in has made one). The case runner pairs `sameAs` steps in detail cases (D175):
  same status, same bytes and same cookie names as their twin. detail-activity passes, with
  its fault controls.
- Detail pages part b3 (XIT-538): the workbench answers `POST {widget.endpoint}/reorder` of a
  detail page's table widget (D92 item 2, D144) through `Calls::reorder()` with the record
  reached first and the rows limited to that record inside the scope; detail-widget-reorder
  passes, with its fault controls.
- Palette part c (XIT-538): `Laravel\PaletteSearch` reads `GET /_xk/palette` (D79, D105, D148,
  D161): `400` without `X-Xitekit` or under `X-Inertia`, null (answer `{modules: []}`) for a
  call outside the contract, while search is off, or with a cursor that does not open; next-page
  cursors sealed for the actor, login session, module and term with a lifetime
  (`CursorLifetime`, 60 minutes by default); `answer()` keeps only the asked module on a next
  page, refuses cursors it did not seal and sends exactly `no-store`. palette-scope passes, with
  its fault controls.
- Notifications part d (XIT-538): `Laravel\Notifications`: `page()` (D156, a bare `400` for
  `0`, `02`, `two`, an empty, negative or repeated `page`), `answer()` (exactly `no-store`),
  `channelOf()`, `settingsFor()` and `ownsChannel()` of the actor's own
  `private-xk.notifications.{key}` channel (D137, D170), `keyOf()` and `resolveKeyUsing()`. The
  `xitekit.run-channels` middleware now also refuses another actor's notifications channel, and
  matches both channel kinds in any case. The case runner checks
  `notifications` cases: `sameAs` read pairs of two ids answer the same bytes (D156), every
  refused read of an actor answers the same bytes (D104), answers carry fresh request ids
  (D159), and the expected effects list exactly the inbox table. notifications-scope passes,
  with its fault controls.
- Search engine part e (XIT-538): `Laravel\EngineSearch` runs the two-phase engine search of
  D124 and D140: `term()` (a server error on a table without an engine search), `rank()` asks
  the engine (filtered by the actor's scope) for candidates with a growing window up to 10000,
  re-checks them through the application's SQL in chunks of 500 and keeps at most 1000 in rank
  order (`Laravel\RankedKeys`: `keys()`, `total()`, `page()`, `inRankOrder()`).
  `ModelOptions::engineHits()` backs a picker's search with engine candidates, kept only when
  their current row is in the source's scope and labelled from the row (D152). The workbench
  searches through an in-memory engine indexed from the seed plus stale documents.
  search-engine-scope passes, with its fault controls.
- Uploads part a (XIT-539): `Laravel\Uploads` (D69, D128, D154): `receive()` answers
  `POST {endpoint}/upload/{name}` (404 for a field the actor is not sent, 403 without the save
  ability, for a readonly or disabled field or a guest, 422 for the parts, the type detected
  from the content, `maxSize` and the per-field pending cap, then 201 with exactly `no-store`).
  The token is `{id}.{secret}`, and only the secret's SHA-256 is cached, bound to the actor, the
  login session (ended at every sign-in and sign-out), the form and the field. `sent()` resolves
  a save's items (`PendingUpload`, or kept ids among the field's `existing`), and one message
  refuses every unusable token. `consume()` takes them once, inside the save, and puts back what
  it took when one is gone. `prune()` deletes stale temporary files. The runner hands multipart
  parts over as Laravel uploaded files. upload-token passes, with its fault controls.
- Media part b (XIT-539): `Laravel\Media` (D130, D164, D214–D220): `answer()` serves a stored
  file after the access decision with its stored type exactly (no added charset), `nosniff`,
  the sandbox CSP, `Cross-Origin-Resource-Policy: same-origin`, exactly `no-store`, and
  `Content-Disposition: attachment` for anything but raster images; one satisfiable `Range` on a
  `GET` without `If-Range` answers 206 with `Content-Range`, any other the whole file; `HEAD`
  sends the same headers. `notFound()` is the one bare 404 of every refusal.
  `contentDisposition()` keeps a name from breaking out of the header. `SecurityHeaders` keeps a
  served file's sandbox CSP alone. `Column::media()` takes an optional display. The runner checks
  `file` bodies, served ranges and 416s, and media refusals as bare same-bytes 404s.
  media-access and media-cells pass, with their fault controls.
- Signed media part c (XIT-539): `Laravel\SignedMedia` (D134, D171, D217): `url()` signs a
  local media path for the signed-in actor and login session (HMAC-SHA256 over the host and the
  raw target, key from `APP_KEY`, actor and per-login secret), at most 15 minutes; `verified()`
  accepts only the unaltered raw query `expires` then `signature` in the same session, host and
  actor, before expiry, and gives the `VerifiedMedia` proof `file()` needs; `file()` adds
  `Referrer-Policy: no-referrer` to the media answer, ranges included; `answer()` marks an answer
  carrying signed URLs `no-store`. `Field::mediaGallery()` takes an optional collection. The
  runner sends `tamper` forms and `queryFrom` steps and checks every refused signed URL as the
  same bare 404. signed-media passes, with its fault controls.
- Signed media redirect part c2 (XIT-539): `Laravel\MediaRedirect` (D143, D164, D217): after a
  signed URL verified and the access was re-checked, `answer()` sends `GET`, `HEAD` and ranged
  requests a bodyless 302 (`no-store`, `Referrer-Policy: no-referrer`) to a temporary storage
  URL the application issues, which ends within 60 seconds and a second before the signed URL;
  it refuses a URL that is no foreign `https` URL or repeats the signed grant, and drops the
  storage's error message. `TemporaryOverrides` carries the type, `no-store` and the attachment
  disposition to sign (`s3()` gives the presigned `GET` options). The runner checks
  `temporaryLocation`. signed-media-redirect passes, with its fault controls.
- Signed media cells and blocks part d1 (XIT-539, D210, D211): the workbench signs the URLs of
  media cells and media blocks through `SignedMedia` and answers those tables, rows and detail
  pages exactly `no-store`; every case with `input.media` registers the media endpoint.
  signed-media-cells and signed-media-blocks pass, with their fault controls.
- Medialibrary bridge part d2 (XIT-539): `Laravel\Spatie\MediaField` for
  `spatie/laravel-medialibrary` (suggested, not required) over a reached owner
  (`Reached::map()` derives one): `existing()` lists a collection as field items (thumbnail
  conversion once generated, optional temporary URLs), `check()` refuses new uploads the library
  would refuse (detected type, `acceptsFile`, `acceptsMimeTypes`, `max_file_size`, disallowed
  extensions, `singleFile` / `onlyKeepLatest` count) with one `ValidationError`, `save()` detaches
  dropped media (their files removed only after the transaction commits), attaches consumed
  uploads with the type the upload call detected and stores the sent order; a late library
  refusal or a value over the collection's count answers `422` under the item.
- Spatie bridges part d3 (XIT-539), each library suggested, not required:
  `Laravel\Spatie\PermissionSet` (`spatie/laravel-permission`: what a subject holds in the
  current team and guard, read once; wildcards through the library's matcher, failing closed on
  malformed names; `viaGate()` for `Gate::before`; `allowAll()`, `none()`),
  `Laravel\Spatie\TagsField` with `TagScope` (`spatie/laravel-tags`: one namespace in one
  locale; suggestions none by default; D60 cleaning and a `422` before anything is written;
  tags the field does not show stay attached) and `Laravel\Spatie\Translatable`
  (`spatie/laravel-translatable`: D71 values without fallback; empty locales forgotten first).
- Spec pin moved to `b5af3c3` (XIT-516, still 1.4.0): form and resolve upload values take kept
  `{id}` or well-formed upload `{token}` items (D69 item 9), never one bare item on a list field,
  at most `maxFiles`; resolve patches of upload fields are checked and bad ones left out; upload
  values skip the nested secret-name walk. `Lint` carries the new `check:schema` rules: D114
  phone values inside groups and repeaters, D69 upload values, and the MCP presets
  `auth.consent` and `profile.mcp` (D241, D242) with `mcpResponse`.
- Spec pin moved to `80edcd7` (spec#89, still 1.4.0): resolve patches with a stray
  non-geographic phone inside a group or repeater are now fixtures, rejected by `Lint`. The
  gitleaks allowlist takes the made-up `xkmcp_pat_` tokens of the D242 fixtures.
- Auth flows part a (XIT-540): `Laravel\Login` for the `auth.login` submit (a limit per
  folded email and IP, IPv6 by its /64, counted before the password and failing closed on a
  store that counts nothing, D178; the same `422` and one hash operation for a wrong password,
  an unknown email, another spelling of an email and an account without a password, D106; a
  new session and CSRF token, a cleared history and a full load of the intended page;
  `withoutRemember()`; Laravel's `Failed` and `Lockout` events), `Login::signedIn()` and
  `Login::signOut()`. The case runner
  replays `auth` cases (`Testing\Cases\AuthCases`, `AuthBackend::provision()`): browser
  restarts keep persistent cookies, `setCookies: "strict"` (D135) is checked.
- Auth flows part b (XIT-540): `Laravel\PasswordReset` (the `auth.forgot` and `auth.reset`
  submits on Laravel's password broker: the same answer for an account, a pending sign-up and
  an unknown email, a mail only for an account, single-use tokens, one `422` on `email` for any
  other token, wrong tokens limited per email and IP and requests per IP, one reset of an
  email at a time, D106, D187; other sessions end through `AuthenticateSession`, built into the
  package with the password change) and `Laravel\SignUps`
  (`auth.register` by link, D107, D158: one pending sign-up per email in the published
  `xitekit_sign_ups` table keyed by the email's hash, with an HMAC of its token, the latest link replaces the earlier one,
  the link ends after its lifetime and on use, the account is created with the latest name and
  never signed in). Mail links are built on `app.url`, never the request's host
  (`AccountLinks`); link pages are exactly `no-store` without a referrer. `Pages::flash()`
  keeps a toast until the next whole page render. The runner checks D106 enumeration pairs (submits
  whole, visits by component, url, errors, schema, head and toasts, cookie names, the preset's
  message), D158 mail (`AuthBackend::sentMail()`: recipients and purposes per step, links on
  the origin, no answer echoing a link or a link page's token) and auth `jarFrom` (D135).
- Auth flows part c (XIT-540): `Laravel\PasswordChange` for the `profile.password` submit
  (D135, D236): a wrong current password is a `422` under `current_password`, attempts limited
  per actor; a change stores the new hash and remember token, keeps the actor signed in on a new
  session id and CSRF token (the `Login` event ends the old login session's tokens and handles),
  clears the browser history, renews this browser's remember-me cookie only when it held a live
  one, and ends the actor's other sessions on routes that carry Laravel's `AuthenticateSession`
  (`auth.session`), as a reset does; the submit refuses to run on a route without it. Both fire
  `Laravel\Events\PasswordChanged`. Case password-change passes.
- Two-factor part a (XIT-541): `Core\Auth\Totp` and `TotpSecret` (RFC 6238, SHA-1/256/512,
  6 or 8 digits, one step either side), `Laravel\TwoFactor` with the sign-in challenge (bound to
  the password hash and secret, `lifetime`, `maxAttempts`, `activeWhen`), its page and submit,
  code checks of one actor serialized under a cache lock with doubling lockouts that an
  accepted code does not lift (D191), recovery codes hashed per actor under every application
  key, `Login::twoFactor()` (same guard required), `TwoFactorStore` with
  `DatabaseTwoFactorStore` (owner = SHA-256 of scope and typed id) and its migration,
  `TwoFactorGuard` (a session of an enrolled actor that never passed the challenge ends; a
  remember-me sign-in passes only with the companion cookie issued by the challenge for this
  factor and remember token, and clears the history once), `NoStore`, the `TwoFactorChanged`
  event. Runner: `factor`, `headAs` (D196),
  `pageTitle` (D177), D173 replayed challenge submits. Cases two-factor-challenge, -expiry,
  -attempt-cap, -throttle and -no-bypass pass.
- Two-factor part b (XIT-541): `TwoFactor::settingsPage()` and `action()` for the
  `profile.twofactor` actions (D76 item 3): plain JSON only, `no-store`, re-authenticated by the
  current password (a code for an actor without one, 5 a minute per actor), `403` for an action
  not offered now; `enable` answers a server-made setup bound to the session and the actor's
  latest sign-in (D155: a sign-in ends every pending setup), `confirm` caps codes per setup,
  counts failures toward the actor's lock (D191), stores the accepted step, binds this session
  to the new factor and ends the others; `recovery-codes` replaces the whole set; `disable`
  deletes the enrollment. `requiredFor()` (no `disable` offered, the guard confines an actor
  without an enrollment: pages `302` to the settings, other calls `403`), `settings()`,
  `allow()`, `issuer()`, `accountNameUsing()`, `bindSession()`. Runner: `factor.uri` (D155).
  Cases two-factor-settings-actions, -enrollment-guard and -shared-lock pass.
- Two-factor part c (XIT-541): `TwoFactor::rememberDevice(days, cookie)` (D76 item 5, D138):
  the challenge offers `remember_device`; a TOTP code (never a recovery code) sets an opaque
  token, stored hashed for 1 to 30 days, in a `__Host-` cookie (`Secure`, `HttpOnly`,
  `SameSite=Lax`, `Path=/`, `Expires` and `Max-Age` on the application clock, kept out of
  cookie encryption, read from the raw `Cookie` header); the actor's correct password then
  skips the challenge. The stored hash is keyed by the actor's credentials (password hash and
  secret), so any password write, a rehash by "log out other sessions" and a new factor end
  it without an event; new codes, `disable`, `PasswordChanged`, `PasswordReset` and
  `OtherDeviceLogout` also delete the rows (`forgetDevices()`). The store prunes expired rows
  and keeps 10 live devices per actor. `AuthBackend::changeAccount()` is new: test adapters
  implementing `AuthBackend` must add it. Runner: `rememberDevice` checks, `deviceOf` logins,
  `account` changes between sessions (D172, `AuthBackend::changeAccount`), the kept device
  cookie, device pairs. Cases two-factor-remember-device and two-factor-setup pass.
- Phone accounts part a (XIT-542): `Laravel\Phone\PhoneAuth` (D109, D111, D114, a port of
  xitekit-rs `phone.rs`) over the application's `PhoneAccounts` (find, create, reset, change
  number) and `OtpSender`: code sign-in and sign-up, reset by an 8-digit code, number change
  with a notice to the old number. Every accepted request answers the same whether or not the
  number has an account; codes are 6+ CSPRNG digits (never all zeros), stored only as an HMAC
  bound to the number, purpose and session, valid 10 minutes with 3 tries; per-number failure
  locks (doubling, at most an hour), per-prefix and global budgets, one code a minute and 5 a
  day per number (a shadow schedule for numbers that get nothing), a cap of numbers per guest
  session and of requests per client (429). `PhoneNumber` refuses non-geographic numbers;
  `OtpLimits` refuses limits that break D109; messages and numbers redact in dumps.
  `AuthBackend::sentCodes()` is new: test adapters implementing `AuthBackend` must add it.
  Runner: auth cases with `identifier: "phone"`, `effects.sms`, code twins in pairs, no code
  sent by a refused CSRF step. Case phone-enumeration passes.
- Sign-in through a provider part b (XIT-542, D215, a port of xitekit-rs `social.rs`):
  `Laravel\Social\SocialAuth` over the application's `SocialAccounts`, with `Provider::google()`
  and `Provider::telegram()` configured from `services.{id}`. The package runs the OpenID Connect
  code flow itself: a single-use flow record per start (10 minutes, bound to the session; a link
  also to the actor and the login session), state, PKCE S256 and a Google nonce, ID token claim
  checks (`iss`, `aud`/`azp`, `exp`, `iat`, `sub`), Telegram tokens verified against its keys
  (RS256 of 2048 bits or more, or ES256; `crit` refused; keys refetched at most once a minute).
  Every refused sign-in answers the same `303` to the login page; the reason goes to the log and
  `SocialAccounts::onEvent()`. A found actor goes through `TwoFactor::signIn()`; Telegram needs
  two-factor. `profile.social` state, form and `link`/`unlink` actions (re-authenticated, ending
  the other sessions); a password reset removes the links. `TwoFactor::endOtherSessions()`,
  `reauthentication()`, `sessionPassed()` and `challengesAt()` are new. A link needs a session
  that passed the current factor and the actor's credentials as of the link request.

- Conformance close-out (XIT-543): spec repinned to 1.6.0 (`b098b06`). D244 idle-session
  warning: `SharedProps::idleSession()` with `Core\Layout\SessionSettings` (`xk.session`, sent only to a signed-in actor on an
  `app` page) and `SessionStatus`, `IdleTimeout::sessionSettings()` with the new
  `xitekit.idle.warn_seconds`, and `SessionEndpoint` for `GET` (passive, `no-store`) and `POST
  {prefix}/session` (the keep-alive, always activity, also under a passive path). The
  notifications poll, `GET {prefix}/session` and the channel authorization endpoint
  (`xitekit.idle.channel_auth`, default `/broadcasting/auth`) never extend an idle session;
  `RunChannels` marks its requests passive. `access/column-hidden-stack-child` now runs, and a
  test fails when an access case of the pinned spec runs nowhere. The access cases run on
  PostgreSQL and MySQL with `XK_TEST_DATABASE_URL` (`docs/ci.md`). Agent docs: `docs/agents/`
  (commands, contract map D35–D244, building apps, security checklist, how-tos) and
  `scripts/check-agents.sh` in `scripts/check-all.sh`.
- Release preparation (XIT-544): `scripts/check-release.sh` (dated CHANGELOG heading, README
  conformance row, spec version, no `version` in `composer.json`, only package files in the
  archive), `docs/release.md`, and the test suite's `memory_limit` set to 1G in
  `phpunit.xml.dist` (the CI image's 128M default stopped the suite).