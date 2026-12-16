# Building an application on xitekit-php

For coding agents that build an admin or cabinet interface on Laravel 13 with this package.
It is the short path: the order of things, what is yours, and the traps. The README has the
auth flows; the tests under `tests/Support/` are complete, tested backends for every access
case of the spec, the best place to copy a handler shape from. All names below are synthetic.

## 1. The split

xitekit gives the wire contract, the page builders (`src/Core`), the Inertia glue and the
security primitives (`src/Laravel`). The application gives its domain, data, actions, scopes,
policies, routes and copy. Anything the builders do not cover goes into the application's own
pages, never into a fork of this package.

## 2. Set up

```sh
composer require xitedev/xitekit
php artisan vendor:publish --tag=xitekit-config       # config/xitekit.php
php artisan vendor:publish --tag=xitekit-migrations   # sign-ups, two-factor tables
```

In `bootstrap/app.php`:

```php
->withMiddleware(fn (Middleware $middleware) => XitekitServiceProvider::middleware($middleware))
```

That puts `SecurityHeaders` and `RequireXitekitHeader` first in the global stack and, in the
`web` group, `SessionBeforeCsrf` in place of Laravel's CSRF middleware, `IgnoreErrorBag`,
`IdleTimeout` and `HandleXitekitRequests`. The provider refuses to serve without them
(`xitekit.check_install`). Share the props of every page once, in a service provider:

```php
Pages::shareUsing(fn (Request $request): SharedProps => $request->user() === null
    ? SharedProps::guest(app()->getLocale())
    : SharedProps::signedIn(app()->getLocale(), SharedUser::make($request->user()->id, $request->user()->name), $menu)
        ->idleSession(IdleTimeout::sessionSettings()));
```

The renderer is `@xitedev/xitekit` (xitekit-vue), pinned on the same spec version as this
package (`spec.lock`). Send `xk.session` (D244) only to a renderer on spec 1.6.0 or later, and
only to actors signed in through a session guard of `xitekit.guard`: the status call answers
`401` to any other. Turning the idle window on ends every open session at its next background
request (it has no last-activity mark yet): do it at a deploy that may sign everyone out.

## 3. A page handler

Every handler has the same shape: check the policy, build, `authorize` the builder for the
actor, read the client's input against what the actor sees, load data in the actor's scope,
render.

```php
public function index(Request $request): Responsable
{
    Gate::authorize('viewAny', Invoice::class);
    $table = InvoiceTable::make()->authorize(fn (string $ability): bool => $request->user()->can($ability));
    $query = Tables::query($request, $table);          // typed, allowlisted; 422 for invalid filters
    [$rows, $total] = $this->invoices($request->user(), $query); // the app binds typed values
    $data = TableData::of($rows, $query->meta($total));

    return Pages::render(Page::table($table, $table->visibleData($data))->queryErrors($query));
}
```

- Build each page in one function shared by the page and its protocol endpoints (buttons,
  options, lazy widgets), so both see the same commands and fields.
- `authorize()` resolves every `->can('ability')` of columns, filters, commands, fields and
  widgets. A gate that was never resolved fails the render.
- Page kinds: `Page::form`, `Page::table`, `Page::dashboard`, `Page::detail`
  (`src/Core/Page.php`). Auth pages use the presets in `src/Core/Auth/AuthForms.php`.
- `Pages::render` fails closed: a page that breaks the contract (a secret-looking unmasked
  value, a bad link, a gate never resolved) answers 500 instead of sending a half-checked
  payload. Read the error and fix the builder call; never post-process the JSON.
- Load relations for the whole page, never per row.

## 4. Scopes: every key from the client

A key the client sends (route parameter, row key, selection, reveal, modal load, option value)
reaches a record only through a `Scope` (`src/Core/Access/Scope.php`). For Eloquent:

```php
$scope = BuilderScope::over(fn () => Invoice::query()->where('team_id', $user->team_id));
$invoice = Records::reachParam($request, 'invoice', $scope)->record;   // 404 outside the scope
```

| Endpoint | Helper |
|---|---|
| Route key (`/invoices/{invoice}`, a detail page) | `Records::reachParam` (no implicit model binding on such a route) |
| Row and global buttons | `Calls::button` |
| Form load, save, validate, resolve, options, generate | `Forms::load`, `Forms::validate`, `Forms::resolve`, `Forms::options`, `Forms::generate` (create-only forms: `Forms::loadCreate`, `validateCreate`, `resolveCreate`, `createOptions`, `generateCreate`); `Forms::save` reads the body, the record is reached through the scope by the handler |
| Selection, bulk runs, reveal, reorder | `Calls::selection`, `Calls::run` / `Calls::runId`, `Calls::reveal`, `Calls::reorder` |
| Option lists | `ModelOptions` |
| Uploads | `Uploads` |
| Child forms | `ParentHandles` |
| Media files and signed URLs | `Media`, `SignedMedia` |
| Run polls and channels | `Runs`, the `xitekit.run-channels` middleware |

A key outside the scope answers exactly like a key that does not exist (404); selections drop
it and runs leave it out. Keep one scope per resource and put the restriction in the query.

## 5. Security defaults you get, and what stays yours

You get: `Secret` never serializes; secret-looking names fail the render unless masked; form
values and table cells are allowlists of what the actor sees (`Table::visibleData`); history
encryption on every page; created secrets only through `Forms::secretSave` and a `CreatedSecret`
(D160, D197); masks through `Mask`; the security headers of `SecurityHeaders`; generic error
pages (`ErrorPages`); the idle-session window (`IdleTimeout`, `config/xitekit.php`) with the
`GET`/`POST /_xk/session` endpoint (`SessionEndpoint`, D244).

Yours: a policy check on every endpoint (page, JSON call, lazy widget, options, upload, media),
scope queries, figures (stats, charts, `meta.total`, menu badges) computed in the actor's
scope, uniqueness checks scoped to the tenant, notification content in scope, realtime
channels authorized, dependency values re-checked on save, a server-side session driver,
`SESSION_ENCRYPT`, cookie flags, masks for every value an actor may not read raw, and no
secrets in URLs, filters, props or logs. Walk `docs/agents/security-checklist.md` for every new
screen.

## 6. Routes for the protocol

| Route | Handler |
|---|---|
| `GET {prefix}/session`, `POST {prefix}/session` | `[SessionEndpoint::class, 'status']`, `[SessionEndpoint::class, 'keepAlive']` (D244) |
| `GET {prefix}/notifications`, reads | `Notifications` (D75, D156) |
| `POST /broadcasting/auth` | behind `xitekit.run-channels` |
| Lazy widget URLs | `Answers::widget`, `Answers::tableWidget` |
| Palette search | `PaletteSearch` |

All of them in the `web` group. `IdleTimeout` treats the notifications poll, `GET
{prefix}/session` and the channel authorization as passive; list every other refreshed URL in
`xitekit.idle.passive_paths`.

## 7. Tests

Write feature tests with denial cases: an actor without the ability, a key outside the scope,
a hidden column's parameter ignored, a masked value never raw. The access cases of the spec run
through `src/Testing/Cases/` against a backend you implement (`ResourceBackend`, `AuthBackend`);
`tests/Support/CaseApp.php` is the package's own.

## 8. Traps

- A page cannot unset a shared head field: share only app-wide `Head` fields.
- Every reorderable, refreshed or polled URL must be passive (`xitekit.idle.passive_paths`).
- Live validation answers through `Forms::validateAnswer`, not a framework validation response.
- Use no implicit route model binding for client keys: it loads the record before the scope.
- The renderer pins the same spec version as this package: repin both together.
- The cache must be shared and count atomically for the throttles, two-factor and phone flows.
