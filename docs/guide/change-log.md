# Change log

xitekit records every create, update and delete of the models you opt in (D249) and serves the
change log page itself. Rows live in the `activity_log` table of spatie/laravel-activitylog v5,
so a PHP and a Rust application read each other's rows. This guide covers writing; the reader
(registry, list, entry page, record history) follows in the next part of XIT-575.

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

## Transactions

spatie writes the row from the model's events, and `HasChangeLog` runs `save()` and
`delete()` in a transaction: a rolled-back write leaves no row, and a row that cannot be
written fails the write. spatie's buffer (`activitylog.buffer.enabled`) writes outside the
transaction and is refused. Only `created`, `updated` and `deleted` are logged (not
`restored`), and the row's description is always the event.

Writes that bypass the model (query builder updates, raw SQL) write nothing. Log them with the
same rules:

```php
ChangeLog::record(Product::class, $id, 'updated', old: $before, new: $after, scope: ['team_id' => 10]);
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

## Known limits

- spatie computes the old values from the attributes the model holds: a column filled by a
  database default after `create()` reads as `null` on the first update unless the model
  declares it in `$attributes` or is refreshed.
- An app's `LogActivityAction::beforeLogging()` callbacks run after xitekit's hook and can add
  data back: keep secrets out of them.
