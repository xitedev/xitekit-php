<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Views;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Xite\Xitekit\Core\Table\ViewState;

/**
 * The views of the package migration's `xitekit_table_views` table. User, tenant, table and
 * name are kept as SHA-256 keys (exact compares whatever the collation; the user's and the
 * tenant's views can be forgotten apart). Each view takes a `slot` from 1 to the table's `max`,
 * unique per owner and table, so parallel saves can never pass the limit; a write that loses
 * a race is retried. A database error is rethrown without its SQL bindings, so view names and
 * filter values never reach a log.
 */
final readonly class DatabaseViewStore implements ViewStore
{
    public const string TABLE = 'xitekit_table_views';

    private const int ATTEMPTS = 3;

    public function __construct(private ?string $connection = null) {}

    public function all(ViewOwner $owner, string $table): array
    {
        $views = array_values(array_map(self::stored(...), $this->guarded(fn (): array => $this->rows($owner, $table)->orderBy('id')->get()->all())));
        // At most one default: the newest one wins if a race left two.
        $newest = array_key_last(array_filter($views, static fn (StoredView $view): bool => $view->default));

        return array_map(static fn (int $at, StoredView $view): StoredView => $view->default && $at !== $newest ? new StoredView($view->id, $view->name, false, $view->state) : $view, array_keys($views), $views);
    }

    public function find(ViewOwner $owner, string $table, string $id): ?StoredView
    {
        return array_find($this->all($owner, $table), static fn (StoredView $view): bool => $view->id === $id);
    }

    public function create(ViewOwner $owner, string $table, StoredView $view, int $max): ?ViewConflict
    {
        return $this->writing(function () use ($owner, $table, $view, $max): ?ViewConflict {
            $kept = $this->all($owner, $table);
            if (array_any($kept, static fn (StoredView $other): bool => $other->name === $view->name)) {
                return ViewConflict::NameTaken;
            }
            $taken = array_map(static fn (mixed $slot): int => is_numeric($slot) ? (int) $slot : 0, $this->rows($owner, $table)->pluck('slot')->all());
            $slot = array_find(range(1, max(1, $max)), static fn (int $slot): bool => ! in_array($slot, $taken, true));
            if ($slot === null || count($kept) >= $max) {
                return ViewConflict::Limit;
            }
            if ($view->default) {
                $this->rows($owner, $table)->update(['is_default' => false]);
            }
            $now = Date::now()->getTimestamp();
            $this->db()->table(self::TABLE)->insert([
                'view_id' => $view->id, 'user_key' => $owner->userKey(), 'tenant_key' => $owner->tenantKey(), 'table_key' => hash('sha256', $table),
                'slot' => $slot, 'name' => $view->name, 'name_hash' => hash('sha256', $view->name), 'state' => self::encode($view->state),
                'is_default' => $view->default, 'created_at' => $now, 'updated_at' => $now,
            ]);

            return null;
        }, fn (): bool => array_any($this->all($owner, $table), static fn (StoredView $other): bool => $other->name === $view->name));
    }

    public function update(ViewOwner $owner, string $table, string $id, ?string $name, ?array $state, ?bool $default): StoredView|ViewConflict|null
    {
        return $this->writing(function () use ($owner, $table, $id, $name, $state, $default): StoredView|ViewConflict|null {
            $kept = $this->all($owner, $table);
            $view = array_find($kept, static fn (StoredView $one): bool => $one->id === $id);
            if ($view === null) {
                return null;
            }
            if ($name !== null && array_any($kept, static fn (StoredView $other): bool => $other->id !== $id && $other->name === $name)) {
                return ViewConflict::NameTaken;
            }
            if ($default === true) {
                $this->rows($owner, $table)->update(['is_default' => false]);
            }
            $changed = new StoredView($id, $name ?? $view->name, $default ?? $view->default, $state ?? $view->state);
            $this->rows($owner, $table)->where('view_id', $id)->update([
                'name' => $changed->name, 'name_hash' => hash('sha256', $changed->name), 'state' => self::encode($changed->state),
                'is_default' => $changed->default, 'updated_at' => Date::now()->getTimestamp(),
            ]);

            return $changed;
        }, fn (): bool => $name !== null && array_any($this->all($owner, $table), static fn (StoredView $other): bool => $other->id !== $id && $other->name === $name));
    }

    public function delete(ViewOwner $owner, string $table, string $id): bool
    {
        return $this->find($owner, $table, $id) !== null
            && $this->guarded(fn (): int => $this->rows($owner, $table)->where('view_id', $id)->delete()) === 1;
    }

    /** Forgets every view of a user, in every tenant and table (D246 item 7: the user goes). */
    public function forgetUser(string $userType, string $userId): int
    {
        $key = new ViewOwner($userType, $userId)->userKey();

        return $this->guarded(fn (): int => $this->db()->table(self::TABLE)->where('user_key', $key)->delete());
    }

    /** Forgets the views of one owner, in every table (the user's membership of the tenant goes). */
    public function forget(ViewOwner $owner): int
    {
        return $this->guarded(fn (): int => $this->db()->table(self::TABLE)->where('user_key', $owner->userKey())->where('tenant_key', $owner->tenantKey())->delete());
    }

    /** Forgets every view in a tenant. */
    public function forgetTenant(?string $tenant): int
    {
        $key = new ViewOwner('-', '-', $tenant)->tenantKey();

        return $this->guarded(fn (): int => $this->db()->table(self::TABLE)->where('tenant_key', $key)->delete());
    }

    /** Forgets every view of a table the application retires. */
    public function forgetTable(string $table): int
    {
        return $this->guarded(fn (): int => $this->db()->table(self::TABLE)->where('table_key', hash('sha256', $table))->delete());
    }

    /**
     * Runs `$write` in a transaction, again when it loses a race on a unique key; a name the
     * owner now uses (`$nameTaken`) ends the retries as that conflict.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @param  Closure(): bool  $nameTaken
     * @return T|ViewConflict
     */
    private function writing(Closure $write, Closure $nameTaken): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->guarded(fn (): mixed => $this->db()->transaction($write, self::ATTEMPTS));
            } catch (UniqueConstraintViolationException) {
                if ($nameTaken()) {
                    return ViewConflict::NameTaken;
                }
                if ($attempt >= self::ATTEMPTS) {
                    throw new RuntimeException('a saved view lost every retry of a race');
                }
            }
        }
    }

    /**
     * Runs a query; a database error other than a unique key race is rethrown without its SQL
     * and bindings.
     *
     * @template T
     *
     * @param  Closure(): T  $query
     * @return T
     */
    private function guarded(Closure $query): mixed
    {
        try {
            return $query();
        } catch (UniqueConstraintViolationException $race) {
            // Only writes race on a unique key, and {@see self::writing()} catches it.
            throw $race;
        } catch (QueryException $error) {
            throw new RuntimeException('the saved views store failed (SQLSTATE '.(is_string($error->getCode()) ? $error->getCode() : (string) $error->getCode()).')');
        }
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }

    private function rows(ViewOwner $owner, string $table): Builder
    {
        return $this->db()->table(self::TABLE)
            ->where('user_key', $owner->userKey())->where('tenant_key', $owner->tenantKey())->where('table_key', hash('sha256', $table));
    }

    /** @param list<array{string, string}> $state */
    private static function encode(array $state): string
    {
        return json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function stored(object $row): StoredView
    {
        $state = ViewState::read(json_decode(is_string($row->state ?? null) ? $row->state : '', true));
        if ($state === null || ! is_string($row->view_id ?? null) || ! is_string($row->name ?? null)) {
            throw new RuntimeException('a stored view is not a view');
        }

        return new StoredView($row->view_id, $row->name, (bool) ($row->is_default ?? false), $state);
    }
}
