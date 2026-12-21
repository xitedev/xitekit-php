# Backlog

Tasks of xitekit-php in order. One task, one pull request, squash-merged; the coordinator issues
the numbers (`XIT-NNN`, in every commit title). A task is done when its pull request is on
`main` with `scripts/check-all.sh` green, an independent review recorded in the PR body (a
security review for the tasks marked **security**) and this file updated.

Goal: **1.0.0 = the package runs the cases** of the pinned spec (xitekit-spec `docs/case-dsl.md`,
"Runner profile"): every case under `fixtures/access/` with every actor it lists passes on
SQLite, PostgreSQL and MySQL; every payload the builders emit validates against the vendored
schemas; a contract map lists every decision from D35 on, with its code and tests (PHP-13).

## Index

| Task | XIT | What | Cases green at the end | State |
|---|---|---|---|---|
| PHP-0 | XIT-530 | Bootstrap: Composer package, testbench workbench, `spec.lock` 1.4.0 and `spec/`, checks (`scripts/check-all.sh`), manual workflow, docs | gate runs | done (#2) |
| PHP-1 | XIT-531 | Core I: canonical JSON, keys, `localHref`, endpoints, masks, money, phone, numbers; the schema test harness | vectors canonical, money, mask; every unit fixture against the schemas | done (#3) |
| PHP-2 | XIT-532 | Core II: tables, the ten column primitives and presets, cells, filters, the table query (D35–D48), table data, `include`, search, reorder, selection, commands | table, column, filter, command fixtures | done (#4, #5, #6, #7) |
| PHP-3 | XIT-533 | Core III: forms and fields (groups, repeaters, steps, translatable values, rules), upload values, created secrets, the options, resolve, validate, generate, load and save requests | form, field, options, upload, validation-error fixtures | done: part 1 fields, forms, nested values, steps, answers (#8); part 2 form call requests (#9); part 3 uploads and command parameters (#10) |
| PHP-4 | XIT-534 | Core IV: dashboards and widgets, charts, detail pages and blocks, layout, menus, head, palette, shared and error props, notifications, auth presets, flow (D228); the case runner core | every payload fixture; cookie and CSP vectors | part 1 (chart data) done (#11); part 2 (dashboards and widgets) done (#12); part 3 (detail pages and blocks) done (#13); part 4a (menus, layout, page chrome) done (#14); part 4b (head, palette, shared and error props, notifications) done (#15); part 5 (auth presets) done (#16); part 6a (runner core: cookie and CSP rules, placeholders, jar, case file checks) done (#17); part 6b (body comparisons, leak scan, read-twin wire, effects) done (#18). The replay that sends steps to the app (headers, twins and pairs, media ranges, multipart) moves to PHP-5, where the adapter can answer them |
| PHP-5 | XIT-535 | **security** Adapter base: provider, routes, `render`, the `xk` prop, `{values}` bodies, page-form answers, throttled submits, `X-Xitekit`, session before CSRF, security headers with CSP nonces, document head, error pages, `localHref` page URLs, idle timeout | security-headers, page-form-errors, rate-limited-submit, idle-session | part a (security headers with CSP nonces, `X-Xitekit` guard, session before CSRF, error bag, untrusted files) done (#19); part b (`Core\Page`, `Pages::render` and the `xk` prop, save bodies, page-form answers, throttled submits and calls, untrimmed passwords) done (#20); part c (error pages, document head, robots tag, `localHref` page URLs, idle timeout, intended page) done (#21); part d1 (resource case runner, page-form-errors, rate-limited-submit) done (#22); part d2 (dashboard case checks, idle-session, security-headers) done (#23) |
| PHP-6 | XIT-536 | **security** Resources and scoping: deny-by-default registry, Eloquent scopes, table answers, `include`, relation counts, masks and reveal, commands and row policies, locked selections, reorder, runs and channels | scoping, column-hidden, filter-invalid-422, table-query-rules, masked-sort-blocked, reveal-audit, include-scope, relation-counts, action-per-row-policy, locked-selection, reorder-invalid, reorder-policy | part a done (#24); part b done (#25); part c1 (bulk runs, reorder moves; reorder-invalid, reorder-policy, locked-selection) done (#26); part c2 (row buttons, run registry and channels, runner `as` and `capture` steps; action-per-row-policy) done (#27) |
| PHP-7 | XIT-537 | **security** Forms on the server: save, validate and load, nested values, readonly and hidden fields, model options, resolve, generators, owner-scoped forms, created secrets, child-form handles | form-readonly, hidden-not-saved, fill-ignores-masked, form-nested-scope, validate-scope, options-scope, resolve-scope, generate-scope, owner-form-calls, created-secret, child-handle, child-depth | part a (load, save, validate, resolve; form-readonly, hidden-not-saved, fill-ignores-masked, form-nested-scope, validate-scope, resolve-scope) done (#28); part b (model options, generators; options-scope, generate-scope) done (#29); part c1 (owner-scoped forms, multipart steps; owner-form-calls) done (#30); part c2 (created secrets; created-secret) done (#31); part d (child-form handles; child-handle, child-depth) done (#32) |
| PHP-8 | XIT-538 | Dashboards, detail pages, palette, notifications, Scout search engine | dashboard-widgets, widget-reorder, detail-blocks, detail-sections, detail-activity, detail-widget-reorder, palette-scope, notifications-scope, search-engine-scope | part a (dashboard widgets: eager and lazy stats, charts, table widgets and their reorder; dashboard-widgets, widget-reorder) done (#33); part b1 (detail blocks, sections, header, bare refusals; detail-blocks, detail-sections) done (#34); part b2 (sealed activity cursors; detail-activity) done (#35); part b3 (detail widget reorder; detail-widget-reorder) done (#36); part c (palette search; palette-scope) done (#37); part d (notifications inbox and channel; notifications-scope) done (#38); part e (engine search and engine-backed pickers; search-engine-scope) done (#39) |
| PHP-9 | XIT-539 | **security** Uploads and media: upload tokens and caps, the media endpoint with `Range`, signed media (stream and redirect), spatie bridges | upload-token, media-access, media-cells, signed-media, signed-media-redirect, signed-media-cells, signed-media-blocks | part a (upload tokens, caps and single use; upload-token) done (#40); part b (media endpoint with `HEAD` and `Range`, media cells; media-access, media-cells) done (#41); part c (signed media URLs; signed-media) done (#42); part c2 (redirect mode; signed-media-redirect) done (#43); part d1 (signed cells and blocks; signed-media-cells, signed-media-blocks) done (#44); part d2 (spatie medialibrary bridge) done (#45); part d3 (permission, tags and translatable bridges) done (#46) |
| PHP-10 | XIT-540 | **security** Auth flows: sign-in and sign-out, reset, sign-up by link, password change, enumeration safety, login throttle | account-enumeration, sign-up-link, password-change, login-throttle | part a (`Login`, auth case runner; login-throttle) done (#47); part b (reset, sign-up by link, mail; account-enumeration, sign-up-link) done (#48); part c (password change, other sessions; password-change) done (#49) |
| PHP-11 | XIT-541 | **security** Two-factor: TOTP, recovery codes, challenge, settings actions, enrollment guard, shared lock, remember-device and its revocations | the ten `two-factor-*` cases | part a (TOTP, the sign-in challenge, per-actor throttle, guard; challenge, expiry, attempt-cap, throttle, no-bypass) done (#50); part b (settings actions, enrollment guard, `factor.uri`; settings-actions, enrollment-guard, shared-lock) done (#51); part c (remember-device and its revocations, `deviceOf`/`account` steps; remember-device, setup) done (#52) |
| PHP-12 | XIT-542 | **security** Phone accounts and external providers (Google, Telegram, D215) | phone-enumeration; provider flow tests | part a (phone accounts, `PhoneAuth`; phone-enumeration) done (#53); part b (Google and Telegram sign-in, `profile.social`) done (#54) |
| PHP-13 | XIT-543 | Conformance close-out: every case on three databases, contract map and its check, agent docs, README conformance table, final security audit | every case | done (#55): spec 1.6.0 (D244, `access/column-hidden-stack-child`), the database matrix, `docs/agents/`, `scripts/check-agents.sh` |
| PHP-14 | XIT-544 | Release 1.0.0 on Packagist (`docs/release.md`, written in this task; the owner's tag) | — | done (#56): `scripts/check-release.sh`, `docs/release.md`, CHANGELOG 1.0.0; tagged `v1.0.0` (1.0.1 followed, XIT-554/555) |
| PHP-15 | XIT-562 | MCP server with OAuth 2.1 (D241–D243): port of xitekit-rs `xitekit-mcp` and the adapter's `mcp` feature, the `auth.consent` and `profile.mcp` pages | denial tests of brief §7 | done: part a (Core\Mcp, consent and profile presets, #61); part b (Core\Mcp\OAuth, #62); part c (server, tokens, #64); part d1 (OAuth clients, #65); part d2 (token, revoke, grants, #66); part d3 (authorize, consent page and decision, #67); part e (profile.mcp, lifecycle, guide, #68); part f (release 1.2.0) |
| PHP-17 | XIT-567 | **security** Spec 1.8.0: the development MCP server for coding agents (D248): `xitekit:mcp` over stdio, docs index, page runs as a user in rolled-back transactions, redaction, doctor | dev-mcp fixtures, dev-schema and dev-docs vectors, item 6 over every access case | done: part a (locks, stdio, docs tools, list-pages, #70); part b (describe-page, page-schema, #71); part c (doctor, item 6, guide) |
| PHP-16 | XIT-560 | Spec 1.7.0: NULLS last, the key as the last sort key and opt-in accent folding (D247), table export to CSV and XLSX (D245), saved views (D246) | table-export, table-views; sort and fold vectors | done: part a repin + D247 (#57), part b export (#58), part c views (#59); 1.1.0 prepared |
| PHP-18 | XIT-575 | **security** Spec 1.9.0: the change log (D249): the `changes` detail block, `HasChangeLog` writer bridge over spatie/laravel-activitylog v5 (secrets never stored, server-set origin), the reader (registry, list, entry, history with read rules in SQL) | change-log and detail fixtures, change-log-secret vectors, `access/change-log` | done: part a (repin 1.9.0, Core `changes` block and change-log rules, #73); part b (writer bridge, #74); part c (reader, `access/change-log` green) |
| PHP-19 | XIT-571 | Typed column references (XIT-568): every name parameter of the builders takes `string\|BackedEnum` (`Core\Name`), `php artisan xitekit:columns` writes a string-backed enum per model table (`--check`, `--all`, `--force` keeping `#[Virtual]` cases); no spec change | the same JSON from enum cases and strings | done |

Carried into PHP-7 (XIT-516): a save refuses a stray non-geographic phone inside a group or
repeater under the child's own key (`The … field does not accept this number.`), as the
reference's nested save check does.

PHP-15 (XIT-562, brief `tasks/XIT-562-xitekit-php-mcp-oauth.md` in xitedev/tasks): parts a Core\Mcp
and the presets, b OAuth pure logic, c the `/mcp` server and personal tokens, d the OAuth
server, e `profile.mcp` and the guide, f release 1.2.0.

## Rules for every task

- **Contract first.** Follow the pinned spec exactly; a gap goes to the spec as a question,
  never decided here.
- **Secure by default.** Every endpoint checks the ability and the scope on every call;
  out of scope answers like unknown; secrets never reach props, URLs, logs or error bodies;
  safe defaults in `config/xitekit.php`. A security task brings denial tests for every rule it
  touches and a security review of its diff.
- **PHP specifics.** `declare(strict_types=1)` everywhere; `===` and `hash_equals`; `random_bytes`
  only; no `unserialize` of anything a client sent; no mass assignment from a request; Unicode
  White_Space trims (never the default `trim()`) and `mb_*` lengths where the spec counts code
  points; canonical JSON as `docs/canonical-json.md` of the spec says.
- **Layers.** `src/Core` imports nothing from Laravel, Inertia, Symfony HTTP, `src/Laravel` or
  `src/Testing` (`scripts/check-layers.sh`).

## PHP-0 (XIT-530): bootstrap

Composer package `xitedev/xitekit` (PHP ^8.5, Laravel ^13, inertia-laravel ^3; dev: testbench,
Pest, Larastan, Pint, opis/json-schema), PSR-4 `Xite\Xitekit\`, auto-discovered
`XitekitServiceProvider` with an empty `config/xitekit.php`, a testbench workbench, `spec.lock`
on spec 1.4.0 (`80edcd7`) with `spec/` vendored by `scripts/sync-spec.sh` and checked by
`scripts/check-spec.sh`, `scripts/check-all.sh` (PHP version, composer validate and audit, Pint,
PHPStan at max level, layers, Pest, spec, scrub, licence, trailers, gitleaks), the manual
workflow, `AGENTS.md`, `CONTRIBUTING.md`, `SECURITY.md`, `docs/ci.md`. No library code yet.

## PHP-1 (XIT-531): Core I

Framework-free building blocks in `src/Core`, each checked against the spec's fixtures:

- `Json\CanonicalJson`: the byte form of `docs/canonical-json.md` (two-space indent, keys in
  UTF-16 order at every depth, ECMAScript number tokens, `JSON.stringify` escaping, one trailing
  newline). Every file under `spec/fixtures` re-encodes to the same bytes.
- `Key` (`$defs/key`, `fromUrl`), `Href` (`href`, `localHref` D25, `navHref`, the encoders and
  `targetProblem`), `Validate` (endpoint, name, identifier, path, sort, command key, CSS class,
  attribute name, color, icon, title, component name, parent handle), `Text` (Unicode
  White_Space and Cc, never ASCII `trim()`), `Number` (safe integers, figures, canonical decimal
  strings, `checkJson`), `Mask` (D113 vectors), `Phone` (wire value and D114 rules).
- `Money\Currency` (ISO 4217 List One, edition 2026-09-17, 165 codes) and `Money\Money` on
  `brick/math` `BigDecimal`: canonicalize, parse, round, convert and divide (HALF_EVEN), format
  (HALF_UP, `NumberFormatter`, exact digits written into a float-shaped layout so no amount goes
  through a float). The format vectors compare only on the ICU version they were recorded on
  (78.3); on another version the test reports the differences and skips.
- Test harness `tests/Support/Spec.php`: opis/json-schema (`CompliantValidator`) over every
  vendored schema, with `pattern` turned from ECMAScript (`u` flag) into PCRE (`\uXXXX`, and the
  ECMAScript `\s` set). Every unit fixture gets the schema's verdict;
  `tests/Support/schema-cannot-reject.txt` lists the 216 invalid fixtures only `check:schema`
  rejects (the same set as xitekit-rs on spec 1.4.0) and fails on drift.

Deferred: parsing phone text and its display strings (`fixtures/phone/parse`, libphonenumber)
come with the phone accounts in PHP-12.

## PHP-2 (XIT-532): Core II

Part 1, `Lint\Lint`: the payload rules JSON Schema cannot express (the spec's `check:schema`,
`scripts/validate.mjs` and `scripts/lib.mjs`), ported rule for rule over decoded JSON
(`stdClass` objects, lists), for every payload kind at once: tables, forms, dashboards, charts,
detail pages, two-factor answers, palette, chrome, flow. Builders lint what they emit; tests
check that no valid unit fixture has a problem and that each of the 216 invalid fixtures the
schemas accept has one. The spec's dictionaries (`i18n/`) are vendored now: preset forms take
their field labels from `auth.field.*`.

Part 2, the table builders in `Core\Table`: `Table`, `Column` (the ten primitives),
`Decoration`, `Filter`, `Search` / `SearchRelation`, `Command`, `Pagination`, `TableInclude`,
and the shared `FormRef`, `Confirm`, `Breadcrumb`, `SelectOption`. Setters check their
argument at once (`InvalidArgumentException`); serializing a table checks the rest and throws
`InvalidPayload`, then runs `Lint`. Ported from xitekit-rs: permission gates (`Access\Gate`,
`can()` / `visibleIf()`, `authorize()`; an unresolved gate throws `UnresolvedPermission`), what
a hidden column takes with it (its filter, sort and search keys, `dependsOnSensitive`, quick
filters), masked columns never sorted, filtered or searched, secret-looking names refused
(`SecretName`, `Secret`, XIT-154), engine search only over ungated, unmasked, non-sensitive
columns (D124), `sortableRows` only in a default order the actor may use (D93). Command
parameter `fields` came with the form fields in PHP-3 (`Command::fields()`, bulk only).

Part 3a, the table query: `TableQuery` reads the raw query string (`QueryString`, never
`parse_str()`) for a page, a plain-JSON client (`include=`, D120) or a table widget
(`TableFeatures`, pinned sorts), applies page, page size (D42), sort (last wins), search
(strict drops relation keys, S5), filters with defaults (D36), blank values (D37), typed
values (D38) and ranges, lists what it dropped in `ignored` with the spec's reasons (Q13), and
fails with `InvalidFilters` (422, or the page with `pageErrors()`, D48). Never a key of a
hidden or masked column, a relation key under one included; filter defaults are checked
(D36, D68). `meta()` builds `TableMeta`.

Part 3b, table data: `TableData`, `Row`, `Cell`, `CellItem`, `Selection`, `RelatedRow` /
`Included` (D120). `Table::visibleData()` sends only what the actor may see: cells of sent
columns, masked cells only as their mask produces them (D113), quick filters only of sent,
decorated filters with a valid value (D90), buttons, links and row confirms of sent row
commands (D96, re-checked against the cells they quote), meta without hidden keys and with
hidden keys reported as `unknown` (Q13), `included` exactly for the applied includes.
`Table::rowConfirm()`, `relatedHref()`, `hasSelection()`, `searchKeys()` (the fields a general
search term may use). Requests: `SelectionRequest` / `SelectedRows`, `ReorderRequest`.
