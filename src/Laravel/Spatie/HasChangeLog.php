<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Spatie;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use JsonException;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Opts an Eloquent model into the change log (D249 item 1), with {@see ChangeLogged} on the
 * class and its morph name in `Relation::morphMap()`:
 *
 *     #[ChangeLogged(subject: 'product', secret: ['vault_code'])]
 *     final class Product extends Model { use HasChangeLog; }
 *
 * spatie/laravel-activitylog v5 writes the row from the model's `created`, `updated` and
 * `deleted` events, and `save()` and `delete()` run in a transaction, so a rolled-back write
 * leaves no row and a row that cannot be written fails the write. {@see ChangeLog}
 * says what a row holds.
 *
 * @phpstan-require-extends Model
 */
trait HasChangeLog
{
    use LogsActivity;

    /** @throws LogicException for a model without a valid declaration */
    protected static function bootHasChangeLog(): void
    {
        ChangeLog::declaration(static::class);
    }

    /**
     * Saves inside a transaction, so a row that cannot be written fails the write (D249 item 1).
     *
     * @param  array{touch?: bool|null}  $options
     */
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(fn (): bool => parent::save($options));
    }

    /** Deletes inside a transaction, as {@see self::save()}. */
    public function delete(): ?bool
    {
        return $this->getConnection()->transaction(fn (): ?bool => parent::delete());
    }

    /**
     * Only the three model events of the spec are logged from the hook (not `restored` or
     * `retrieved`). An application's own event is written with {@see ChangeLog::record()}.
     *
     * @return Collection<int, string>
     */
    protected static function eventsToBeRecorded(): Collection
    {
        return collect(['created', 'updated', 'deleted']);
    }

    public function getActivitylogOptions(): LogOptions
    {
        $declaration = ChangeLog::declaration(static::class);
        $options = LogOptions::defaults()
            ->logAll()
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->logExcept(ChangeLog::ignored($declaration));
        if ($declaration->log !== null) {
            $options->useLogName($declaration->log);
        }

        return $options;
    }

    /**
     * @internal spatie's hook
     *
     * @throws JsonException
     */
    public function beforeActivityLogged(Model $activity, string $eventName): void
    {
        ChangeLog::prepare($this, $activity, $eventName);
    }

    /**
     * An update whose changes are all secret-free non-scalars or ignored writes nothing.
     *
     * @param  array<string, mixed>  $changes
     *
     * @throws JsonException
     */
    protected function shouldSkipEmptyLog(array $changes): bool
    {
        return ChangeLog::emptyUpdate($this, $changes) || (($changes['attributes'] ?? []) === [] && ($changes['old'] ?? []) === []);
    }
}
