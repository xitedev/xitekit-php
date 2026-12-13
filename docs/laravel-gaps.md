# Laravel behaviours the adapter works around

Each row is a place where Laravel (or Symfony HttpFoundation under it) does something the spec
does not allow, what the adapter does instead, and the test that pins it. Rows are added by the
adapter tasks (PHP-5 on).

| Behaviour | Why it matters | Adapter answer | Pinned by |
|---|---|---|---|
| The router matches the percent-decoded path (`rawurldecode`), so `/%5Fxk/table/x` routes to `/_xk/table/x` | A prefix check on the path as sent would let such a URL skip `X-Xitekit` (D24) | `Protocol::requestUnder` guards a path that is under the prefix as sent **or** decoded; guest paths count only when both are under the guest prefix | `tests/Feature/Adapter/ProtocolGuardsTest.php` |
| Symfony adds `private` to a `Cache-Control` without `public`/`private` (`no-store` goes out as `no-store, private`) | The spec pins exactly `no-store` on child calls (D131) and other answers | `Http\ExactHeaderBag::cacheControl($response, 'no-store')` | `tests/Feature/Adapter/SecurityHeadersTest.php` |
| Symfony also sorts `Cache-Control` directives (`immutable, max-age=…, public`) and computes one (`no-cache, private`) when the handler set none | `SecurityHeaders` must tell "the handler set one" from "Symfony computed one" | the computed defaults (`no-cache, private`, `private, must-revalidate`) count as unset | `SecurityHeadersTest` |
| `PreventRequestForgery` skips CSRF while running unit tests | Denial tests of forged calls would pass vacuously | tests put `Tests\Support\EnforcedCsrf` (runs the rest of the stack outside the `testing` environment) right before `SessionBeforeCsrf` | `ProtocolGuardsTest` |
| `abort(403)` without a message answers `{"message": ""}` to a JSON client | Not the bare refusal body the spec shows | error answers move to the adapter's error rendering (PHP-5 error pages) | — |
| `PreventRequestForgery::hasValidOrigin` passes a state-changing request with `Sec-Fetch-Site: same-origin` without a CSRF token | A browser call from the app's own origin with a missing or stale token answers `200`, not the `419` of security.md §2; a cross-site request still needs the token, and a guest JSON call still gets `401` first | accepted: browsers set `Sec-Fetch-Site` themselves and pages cannot forge it, so it is as strong as the token against cross-site forgery; Laravel 13 has no switch to turn it off | `ProtocolGuardsTest` |
| Laravel's own global middleware (`ValidatePathEncoding`, `ValidatePostSize`, maintenance mode) refuse before inner middleware runs | Their 400/413/503 answers would carry no security headers (D163) | `XitekitServiceProvider::middleware()` prepends `SecurityHeaders` and `RequireXitekitHeader`, and the provider refuses to serve without them | `SecurityHeadersTest`, `ProtocolGuardsTest` |
