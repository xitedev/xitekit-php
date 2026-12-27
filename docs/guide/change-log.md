# Change log

xitekit records every create, update and delete of the models you opt in (D249) and serves the
change log page itself. Rows live in the `activity_log` table of spatie/laravel-activitylog v5,
so a PHP and a Rust application read each other's rows. The first half of this guide covers
writing, the second half the reader (registry, list, entry page, record history).

## Opt a model in

```sh
composer require spatie/laravel-activitylog:^5
php artisan vendor:publish --provider="Spatie\Activitylog\ActivitylogServiceProvider" --tag="activitylog-migrations"
```

```php
use Illuminate\Database\Eloquent\Relations\Relation;
use Xite\Xitekit\Laravel\Spatie\ChangeLogged;
use Xite\Xitekit\Laravel\Spatie\HasChangeLog;

#[ChangeLogged(subject: 'product', secret: ['vault_code'], json: ['settings'], ignore: ['views'], scope: ['team_id'])]
final class Product extends Model
{
    use HasChangeLog;
}

// In a service provider: the morph name, never the class name, is what the row stores.
Relation::enforceMorphMap(['product' => Product::class]);
```

- `subject` is required and must be the class's (first) entry in `Relation::morphMap()`,
  registered before the model is first used; the model refuses to boot otherwise. The causer
  (the signed-in user) must be in the morph map too, or the write fails.
- **Secrets are never stored**: names secret by the spec's rule (`password`, `*_token`, `*_key`,
  `pin`, …), the model's hidden attributes, encrypted and `hashed` casts and the declaration's
  `secret`. A custom cast or accessor that encrypts cannot be detected: declare it `secret`. A changed
  secret is listed by name in `properties.xitekit.secretChanged`, its value is nowhere.
- Non-scalar attributes (array, JSON, collection casts) are left out unless named in `json`; a
  named one is stored as canonical JSON with every secret-named member dropped.
- `created_at`, `updated_at` and `ignore` are not logged; an update that changes nothing
  logged writes no row.
- `scope` names the attributes stored in `properties.xitekit.scope`, so entries of a deleted
  record stay visible to the actors of its scope.
- `log` is the `log_name` the rows go to (D250), a name like an own event (`items`, `orders`);
  without it, the library's default (`default`).

## Transactions

spatie writes the row from the model's events, and `HasChangeLog` runs `save()` and
`delete()` in a transaction: a rolled-back write leaves no row, and a row that cannot be
written fails the write. spatie's buffer (`activitylog.buffer.enabled`) writes outside the
transaction and is refused. Only `created`, `updated` and `deleted` are logged from the model (not
`restored`), and the row's description is always the event.

Writes that bypass the model (query builder updates, raw SQL) write nothing. Log them with the
same rules. An application's own event (`published`, `price_checked`) is written only this way
(D250): a name of lower-case letters, digits and `_`, starting with a letter, at most 64
characters. Sides the event has are stored; empty sides are dropped. An own event with no side
and no `secretChanged` is a **note** (`attribute_changes` `{}`). An own event whose only
changes were attributes `record` leaves out becomes a note too, where an `updated` would write
nothing. Event names are code, never data.

```php
ChangeLog::record(Product::class, $id, 'updated', old: $before, new: $after, scope: ['team_id' => 10]);
ChangeLog::record(Product::class, $id, 'published', old: ['status' => 'draft'], new: ['status' => 'listed'], scope: ['team_id' => 10]);
ChangeLog::record(Product::class, $id, 'price_checked', old: [], new: [], scope: ['team_id' => 10]);
```

## Origin

Each row records where the change came from, set by the server only:

| Origin | When |
|---|---|
| `ui` | page routes and `/_xk/` calls (`HandleXitekitRequests`, web group) |
| `api` | routes behind `xitekit.change-log-origin:api` |
| `mcp` | tool calls of the MCP server; the causer is the token's user |
| `console` | `php artisan` commands |
| `queue` | a queued job, which runs under the origin of the code that dispatched it (`queue` without one) |
| `system` | anything else |

No header, parameter or body member changes it. A job's carried origin is sealed with the app
key, so a value put in the queue by anything else reads as `queue`. Work that runs after the
route returns (`dispatchAfterResponse`, `defer()`, streamed bodies) runs as `system`, and
`Event::fake()` in tests silences the job and command listeners.

## Reading: the registry and the routes

```php
use Xite\Xitekit\Laravel\ChangeLog\{ChangeLogCausers, ChangeLogField, ChangeLogReader, ChangeLogSubject, Reach};

$teamOr = fn (string $bypass) => fn (User $user): Reach => $user->can($bypass) ? Reach::all() : Reach::team('team_id', $user->team_id);

$log = ChangeLogReader::make(fn (User $user): bool => $user->can('changelog.view'))
    ->unregistered(fn (User $user): bool => $user->can('changelog.view_unregistered'))
    ->event('published', 'Put on sale')
    ->log('orders', 'Orders')
    ->log('imports', 'Imports')
    ->reach(fn (User $user): Reach => Reach::team('tenant_id', $user->tenant_id))
    ->causers(ChangeLogCausers::make('user', 'users', 'name')->reach($teamOr('users.view_any')))
    ->subject(
        ChangeLogSubject::model(Product::class, 'Product', fn (User $user): bool => $user->can('products.view'))
            ->reach($teamOr('products.view_any'))
            ->field(
                ChangeLogField::make('name', 'Name'),
                ChangeLogField::make('price', 'Price')->sensitive(fn (User $user): bool => $user->can('products.price.unmask')),
                ChangeLogField::make('internal_code', 'Internal code')->see(fn (User $user): bool => $user->can('products.internal.view')),
            ),
    );

Route::middleware(['web', 'auth'])->group(function () use ($log): void {
    Route::get('/change-log', fn (Request $request) => $log->index($request, $request->user()));
    Route::get(ChangeLogReader::ENDPOINT, fn (Request $request) => $log->index($request, $request->user()));
    Route::get('/change-log/{id}', fn (Request $request, string $id) => $log->show($request, $request->user(), $id));
});
```

`ChangeLogSubject::model()` reads the morph name, the table, the key, the soft-delete column,
the scope snapshot (`scope:`) and the declared secrets from the model; `ChangeLogSubject::make()`
takes them by hand. Pass the subject's own read ability and the same row scope as its list.

`index()` answers the list page on a visit and its rows on a plain-JSON data call; `show()`
answers the entry page (a `fields` block and a `changes` block). Every rule of D249 item 7 runs
in the SQL query, before paging and counting: an entry shows only when its type is registered,
the actor holds that subject's ability and the record is in the actor's reach now (a record that
is gone: the bypass, or a stored scope snapshot equal to the actor's values), and an update
whose only changes are fields the actor may not see is absent. Fields are shown only when
declared and seen; sensitive fields without unmask, secrets (declared, by name, or listed in the
entry's `secretChanged`) are masked items. Causers show by name only within the causer reach.

Own events (D250): `event($name, $title)` is the title on the list, the entry and the history
(undeclared names show as stored). A note is visible to every actor who may read the record and
has no `changes` block; an own event that stores a side or `secretChanged` follows an update's
visibility, and its `changes` block is sent as `event: updated` so a renderer pinned on 1.9.0
reads it. `log($name, $title)` limits every surface to those logs (byte for byte, so a
case-insensitive collation does not read `Orders` for `orders`); with two or more the list has a
`log` filter after `type`. `reach()` on the reader narrows every surface by columns of the
activity table itself (a tenant column the application adds), fail-closed: no pair or a `null`
column reaches nothing, the same `404` as unknown. It never replaces a subject's scope.

Fail closed: without a `reach`, a subject reaches no record and every causer is "someone";
write `Reach::all()` for the bypass. A reach value that is `null` reaches nothing. An actor with
the unregistered ability sees entries of unregistered types and of records gone without a
matching snapshot with every attribute masked, never a record inside the registry that is out of
its reach. Every answer is `Cache-Control: no-store`; refusals are bare (`403` without the log's
ability, the same `404` for a hidden, unknown or malformed entry id); a `type` value outside the
actor's options is a `422` on a data call.

## History on a record page

```php
$load = $log->history($request->user(), 'product', $product->getKey());
if ($load !== null) {
    $paging = ActivityPaging::for($request, (string) $product->getKey(), 'history', '/_xk/products/history');
    $detail->block($paging->block(ActivityBlock::make('history')->href($log->historyHref('product', $product->getKey())), $load));
}
```

`history()` is null for an actor without the change log ability (leave the block out). Its
"load more" endpoint answers `$paging->answer(ActivityPaging::request($request), true, $load)`
with a fresh `history()` loader, which re-runs every rule.

## Known limits

- spatie computes the old values from the attributes the model holds: a column filled by a
  database default after `create()` reads as `null` on the first update unless the model
  declares it in `$attributes` or is refreshed.
- An app's `LogActivityAction::beforeLogging()` callbacks run after xitekit's hook and can add
  data back: keep secrets out of them.
- The reader's dictionary texts are English and Ukrainian (any other locale reads English).
- The subject cell carries no `href`, and the log has no export.
- Keys compare as text (`CAST(.. AS TEXT)`, `CHAR` on MySQL), so the record lookups use no index
  on `subject_id`; on MySQL both tables should share a collation. The reader's case runs on
  SQLite and PostgreSQL; MySQL is not run locally yet.
- A stored scope snapshot member that is a JSON array or object (not written by xitekit) can
  match in SQL; the row check then shows such an entry masked to unregistered readers only.
