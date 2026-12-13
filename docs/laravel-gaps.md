# Laravel behaviours the adapter works around

Each row is a place where Laravel (or Symfony HttpFoundation under it) does something the spec
does not allow, what the adapter does instead, and the test that pins it. Rows are added by the
adapter tasks (PHP-5 on).

| Behaviour | Why it matters | Adapter answer | Pinned by |
|---|---|---|---|
| The router matches the percent-decoded path (`rawurldecode`), so `/%5Fxk/table/x` routes to `/_xk/table/x` | A prefix check on the path as sent would let such a URL skip `X-Xitekit` (D24) | `Protocol::requestUnder` guards a path that is under the prefix as sent **or** decoded; guest paths count only when both are under the guest prefix | `tests/Feature/Adapter/ProtocolGuardsTest.php` |
| Symfony adds `private` to a `Cache-Control` without `public`/`private` (`no-store` goes out as `no-store, private`) | The spec pins exactly `no-store` on child calls (D131) and other answers | `Http\ExactHeaderBag::cacheControl($response, 'no-store')` | `tests/Feature/Adapter/SecurityHeadersTest.php` |
| Symfony also sorts `Cache-Control` directives (`immutable, max-age=…, public`) and computes one (`no-cache, private`) when the handler set none | `SecurityHeaders` must tell "the handler set one" from "Symfony computed one" | the computed defaults (`no-cache, private`, `private, must-revalidate`) count as unset | `SecurityHeadersTest` |
| `PreventRequestForgery` skips CSRF while running unit tests | Denial tests of forged calls would pass vacuously | tests bind `Tests\Support\EnforcedCsrf` (CSRF on) in place of `SessionBeforeCsrf` | `ProtocolGuardsTest` |
| `abort(403)` without a message answers `{"message": ""}` to a JSON client | Not the bare refusal body the spec shows | error answers move to the adapter's error rendering (PHP-5 error pages) | — |
