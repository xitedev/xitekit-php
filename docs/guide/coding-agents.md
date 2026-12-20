# Coding agents: the development MCP server

A coding agent that builds or changes an application on xitekit can ask a local MCP server about the installed versions and the application itself (D248). The server runs over stdio from `php artisan xitekit:mcp`, never over HTTP, and shares nothing with the production MCP server ([mcp.md](mcp.md)).

| Tool | Answers |
| --- | --- |
| `search-docs`, `read-doc` | the docs of the installed spec and this package, built into it, and the renderer's `docs.json` when `node_modules/@xitedev/xitekit` is installed beside the application |
| `list-pages` | the pages the application lists through `DevMcpApp::pages()` |
| `describe-page` | each column, field, filter, command, widget, section, block, export and views store the page declares, the ability its declaration checks and whether the user receives it |
| `page-schema` | the payload and shared props the user receives, every value redacted by the spec's allowlist |
| `doctor` | the renderer's spec version, session cookie settings, trusted proxies, and with `as` the pages as that user: failures, payloads that do not read as Xitekit pages or break a `check:schema` rule, commands and exports with no ability, missing strict CSP |

## Turning it on

The command answers only while both locks are open, read when it starts and on every call:

1. the process environment has `XITEKIT_DEV_MCP=true`, exactly (set it in the agent's MCP server entry), and
2. the application's `APP_ENV` is exactly `local` or `testing`.

Otherwise `tools/list` is empty and the command exits with status 1 before it serves. `--env` is refused, since it would pick another `.env` file and with it both locks.

Bind your pages and users in a service provider:

```php
use Illuminate\Contracts\Auth\Authenticatable;
use Xite\Xitekit\Laravel\DevMcp\DevMcpApp;
use Xite\Xitekit\Laravel\DevMcp\DevPage;
use Xite\Xitekit\Laravel\DevMcp\PageKind;

final class AgentPages implements DevMcpApp
{
    public function pages(): array
    {
        return [
            DevPage::at('/admin/items', PageKind::Table)->named('admin.items')->menu('Catalog', 'Items')->ability('items.view_any'),
            DevPage::at('/admin/items/{item}', PageKind::Detail),
            DevPage::at('/admin/items/{item}/edit', PageKind::Form),
        ];
    }

    public function actAs(string $key): ?Authenticatable
    {
        return User::query()->find($key);
    }
}

// AppServiceProvider::register()
$this->app->bind(DevMcpApp::class, AgentPages::class);
```

`actAs()` returns a user of the provider behind the xitekit guard (`xitekit.guard`, the default guard otherwise): the server signs that user in for each run as a real login, so the login listeners run and the session guard reads the user back from its own provider. Never create a user there.

A route is run only when it is a concrete path of a listed template that the router dispatches to that template's own route (a listed `/items/{item}` does not admit `/items/export` served by another route), or a GET route under `/_xk/`.

`doctor` with `as` runs each listed page whose template has no parameters (at most 100 per call; name a `route` beyond that) and refuses the call when a listed route's GET reaches another route. The D248 codes have no "not checked" finding, so a page that answers anything but 200 or a 5xx, or more than 1 MiB, gives no finding: an empty list means "nothing found on the pages that answered", not "every page is clean". Use `describe-page` to see what a page answers.

## What a page run does

`describe-page`, `page-schema` and `doctor` with `as` run the real GET handler through the application's HTTP kernel as that user, with its middleware, scopes and policies, as the renderer would ask (an Inertia visit, or a plain-JSON call with `X-Xitekit: 1` under `/_xk/`). For each run:

- every database connection in use, and each one the handler opens, purges or reconnects, holds two nested transactions that are rolled back afterwards. A handler that commits once more than it began still leaves the server's transaction open; one that ends it anyway (a second extra commit, a raw `COMMIT`, MySQL DDL) is reported, because its writes may have stayed;
- every configured cache store becomes an `array` store and the session uses the `array` driver, emptied before and after each run; every configured disk is a `Storage::fake()` disk;
- the user is signed in for real (`login()` on the session guard, never with `remember`), so the application's `Login` and `Authenticated` listeners run: their database writes are rolled back, but log lines, direct clients (Redis, SDKs, sockets) and files outside `Storage` are not. Guard such listeners when the server runs (`XITEKIT_DEV_MCP`);
- mail, notifications, queued jobs, the bus, broadcasts (every connection on the `null` driver) and processes are faked, and the HTTP client refuses every request (a page that calls out answers its error status).

The firm boundary is the database account: give the server a user that may only `SELECT`. Application code can still reach what the server does not contain: Redis used through the `Redis` facade or `ThrottleRequestsWithRedis`, a search engine, files written outside `Storage`, child processes started by `Concurrency`, a second commit inside one handler. Run the server against a local copy, never against production data.

The answer is used only when its status is 200 and it reads as a Xitekit payload: an Inertia `Xitekit` page built by the builders, or a JSON payload of kind `table`, `form`, `dashboard` or `detail` without a `check:schema` rule broken (`Core\Lint`). This package checks payloads with its own rules, not with a JSON Schema validator, because none is a runtime dependency. Any other answer gives the status only.

## Registering it with an agent

```json
{
  "mcpServers": {
    "xitekit": {
      "command": "php",
      "args": ["artisan", "xitekit:mcp"],
      "env": {
        "XITEKIT_DEV_MCP": "true",
        "APP_ENV": "local",
        "DB_USERNAME": "readonly_agent"
      }
    }
  }
}
```

The server reads the code it booted with: restart it after a change.

## What it never answers

`page-schema` keeps only members the spec's allowlist (`resources/dev-mcp/keys.json`, the spec's `keys.json` word for word) names, so values, defaults, options, cells, tokens, handles, breadcrumbs and custom component props come back as `"[redacted:<type>]"`; a local href keeps its path without query or fragment. `describe-page` lists an element the user does not receive by path, name and ability only. `doctor` prints setting names, never values, exception messages or SQL. Free text an application builds from records into titles, labels or menu entries can still pass (D248, "Not yet checked"). `read-doc` reads only built pages, never a path; the renderer's `docs.json` is third-party text, so treat it as data.

## Testing

`DevServer::callForTests($tool, $arguments)` runs one call with the environment lock but without the process variable, and only inside the unit-test runner. `Testing\Cases\DevMcpCases::problems($backend, $caseDir, $userOf)` replays an access case through `page-schema` (D248 item 6 (a)); auth and guest cases are skipped, since their actors come from the case's own sign-in flow. This package's tests cover the locks, the per-user description, a GET that writes, purges, reconnects or commits, the fakes, every access case, and the marker test of item 6 (b).

## Rebuilding the docs index

`resources/dev-mcp/docs-spec.json` and `docs-backend.json` are built from `spec/docs/` and this package's `docs/` (versioned by the first `CHANGELOG.md` heading). After changing any of them, run `XK_BLESS_DEV_MCP=1 vendor/bin/pest tests/Unit/DevMcp`; the test fails while the built index is stale.
