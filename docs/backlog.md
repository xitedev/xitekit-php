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
| PHP-0 | XIT-530 | Bootstrap: Composer package, testbench workbench, `spec.lock` 1.4.0 and `spec/`, checks (`scripts/check-all.sh`), manual workflow, docs | gate runs | in review |
| PHP-1 | XIT-531 | Core I: canonical JSON, keys, `localHref`, endpoints, masks, money, phone, numbers; the schema test harness | vectors canonical, money, phone, i18n | |
| PHP-2 | XIT-532 | Core II: tables, the ten column primitives and presets, cells, filters, the table query (D35–D48), table data, `include`, search, reorder, selection, commands | table, column, filter, command fixtures | |
| PHP-3 | XIT-533 | Core III: forms and fields (groups, repeaters, steps, translatable values, rules), upload values, created secrets, the options, resolve, validate, generate, load and save requests | form, field, options, upload, validation-error fixtures | |
| PHP-4 | XIT-534 | Core IV: dashboards and widgets, charts, detail pages and blocks, layout, menus, head, palette, shared and error props, notifications, auth presets, flow (D228); the case runner core | every payload fixture; cookie and CSP vectors | |
| PHP-5 | XIT-535 | **security** Adapter base: provider, routes, `render`, the `xk` prop, `{values}` bodies, page-form answers, throttled submits, `X-Xitekit`, session before CSRF, security headers with CSP nonces, document head, error pages, `localHref` page URLs, idle timeout | security-headers, page-form-errors, rate-limited-submit, idle-session | |
| PHP-6 | XIT-536 | **security** Resources and scoping: deny-by-default registry, Eloquent scopes, table answers, `include`, relation counts, masks and reveal, commands and row policies, locked selections, reorder, runs and channels | scoping, column-hidden, filter-invalid-422, table-query-rules, masked-sort-blocked, reveal-audit, include-scope, relation-counts, action-per-row-policy, locked-selection, reorder-invalid, reorder-policy | |
| PHP-7 | XIT-537 | **security** Forms on the server: save, validate and load, nested values, readonly and hidden fields, model options, resolve, generators, owner-scoped forms, created secrets, child-form handles | form-readonly, hidden-not-saved, fill-ignores-masked, form-nested-scope, validate-scope, options-scope, resolve-scope, generate-scope, owner-form-calls, created-secret, child-handle, child-depth | |
| PHP-8 | XIT-538 | Dashboards, detail pages, palette, notifications, Scout search engine | dashboard-widgets, widget-reorder, detail-blocks, detail-sections, detail-activity, detail-widget-reorder, palette-scope, notifications-scope, search-engine-scope | |
| PHP-9 | XIT-539 | **security** Uploads and media: upload tokens and caps, the media endpoint with `Range`, signed media (stream and redirect), spatie bridges | upload-token, media-access, media-cells, signed-media, signed-media-redirect, signed-media-cells, signed-media-blocks | |
| PHP-10 | XIT-540 | **security** Auth flows: sign-in and sign-out, reset, sign-up by link, password change, enumeration safety, login throttle | account-enumeration, sign-up-link, password-change, login-throttle | |
| PHP-11 | XIT-541 | **security** Two-factor: TOTP, recovery codes, challenge, settings actions, enrollment guard, shared lock, remember-device and its revocations | the ten `two-factor-*` cases | |
| PHP-12 | XIT-542 | **security** Phone accounts and external providers (Google, Telegram, D215) | phone-enumeration; provider flow tests | |
| PHP-13 | XIT-543 | Conformance close-out: every case on three databases, contract map and its check, agent docs, README conformance table, final security audit | every case | |
| PHP-14 | XIT-544 | Release 1.0.0 on Packagist (`docs/release.md`, written in this task; the owner's tag) | — | |

Later (number from the coordinator): the MCP and OAuth layer, after the reference
implementation in xitekit-rs ships.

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
on spec 1.4.0 (`7dfabfd`) with `spec/` vendored by `scripts/sync-spec.sh` and checked by
`scripts/check-spec.sh`, `scripts/check-all.sh` (PHP version, composer validate and audit, Pint,
PHPStan at max level, layers, Pest, spec, scrub, licence, trailers, gitleaks), the manual
workflow, `AGENTS.md`, `CONTRIBUTING.md`, `SECURITY.md`, `docs/ci.md`. No library code yet.
