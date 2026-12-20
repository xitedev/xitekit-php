# Security checklist

Part A is for changes to this repository; part B for every screen, form, command or endpoint
an application builds with it. The full model is xitekit-spec `docs/security.md`.

## A. Before every push to this repository

Walk the whole diff from `origin/main` through this list.

1. **Contract.** Follow the pinned spec (`spec.lock`, `spec/`) exactly. No silent divergence:
   choices go in the commit body and `CHANGELOG.md`. Never decide a spec question here and
   never edit `spec/` by hand.
2. **URLs and keys.** `localHref` and endpoint rules stay enforced. A target that is not
   same-origin is a failure (500), never an open redirect. Row keys stay
   `common.schema.json#/$defs/key`.
3. **Secrets.** No password or secret echo in answers, logs, flash, throttle messages or tests.
   Password inputs are never trimmed (`FormValues`). Test data is synthetic (`example.test`);
   gitleaks stays as strict as it is.
4. **Injection.** Typed filter and search values are never interpolated into SQL by the
   package; the application receives typed values and binds them. Control characters never
   reach the application as accepted text.
5. **Fail closed.** Building or parsing a payload the spec forbids keeps failing. Hidden and
   gated entries stay absent. Never answer `200` where a case pins a refusal.
6. **Scope.** Every helper that takes a key from the client takes a `Scope`; out of scope
   answers exactly like unknown, in status, body and headers.
7. **Caching and headers.** An answer that carries a grant (a token, a handle, a secret, a
   signed URL, a channel grant, a session status) stays exactly `Cache-Control: no-store`
   (`Http\ExactHeaderBag::cacheControl`). `SecurityHeaders` keeps its strict CSP and
   `no-store` defaults.
8. **Per-login state.** Tokens, handles, bound runs, cursors and signed URLs stay bound to the
   actor and the login session, and end on sign-in, sign-out and password changes.
9. **Idle sessions.** Background requests (refreshing widgets, the notifications poll, the
   session status, channel authorization) never extend an idle session (D161, D244).
10. **Names.** No private application, company, host or person names in this public
    repository or a commit message.
11. **Checks.** `bash scripts/check-all.sh` (`docs/agents/commands.md`), then an independent
    review of the diff (a security review for security work); fix or decline each finding and
    record the outcome in the pull request.

## B. Every application screen, form, command or endpoint

1. A policy check on every call: the page, each JSON call under `/_xk/`, lazy widgets, options,
   uploads, downloads, media. A URL on the wire is not a grant.
2. Every client key goes through the resource's `Scope` (`BuilderScope::over`); a test shows
   that a key outside the scope gets the same answer as an unknown key.
3. No secrets in props, URLs, filters, sort or search keys, `dependsOn` values or flash. Show a
   created secret once, through `Forms::secretSave` and `CreatedSecret`.
4. Every value an actor may not read raw is masked with `Mask`; reveal goes through
   `Calls::reveal` with its own permission and an audit entry.
5. Gated parts use `->can('ability')` and the builder is `authorize`d for the actor before
   rendering; a hidden command, option source or generator answers `404`.
6. Messages do not reveal whether an account, a record or a unique value exists.
7. No inline scripts and no third-party origins; `XitekitServiceProvider::middleware()` stays
   installed; pages, `/_xk/` and media are outside `cors.paths`.
8. No implicit route model binding for client keys; breadcrumbs and media owners come from
   reached records.
9. Figures (stats, charts, `meta.total`, menu badges), notification content and custom page
   props are computed in the actor's scope.
10. A server-side session driver, `SESSION_ENCRYPT=true`, secure cookies, `SameSite=Lax`, a
    shared cache that counts atomically, `TrustProxies` set to the real proxies.
11. Denial tests ship with the screen: without the ability, outside the scope, a hidden
    column's parameter ignored, a masked value never raw.
12. MCP (`docs/guide/mcp.md`): every tool names the permission of the matching screen and calls
    the same action; no account-security tool; `owns()` names the MCP user model; `user()` refuses
    blocked and deleted actors and every lifecycle change revokes (`McpServer::revokeAll()`); the
    consent and profile routes sit behind the actor's `auth` guard, `auth.session` and
    `TwoFactorGuard`, the MCP and OAuth routes outside the `web` group.
