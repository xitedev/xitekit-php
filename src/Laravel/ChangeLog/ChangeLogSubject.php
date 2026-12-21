<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\ChangeLog;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use InvalidArgumentException;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Name;
use Xite\Xitekit\Laravel\Spatie\ChangeLog as SpatieChangeLog;

/**
 * One registered subject of the change log (D249 item 6): a morph name the log shows, who reads
 * it (the subject's own read ability), the rows the actor reaches now (the same scope as its
 * own list), the declared fields and the scope snapshot columns that show an entry of a record
 * that is gone.
 */
final class ChangeLogSubject
{
    private string $key = 'id';

    private ?Closure $reach = null;

    /** @var list<string> */
    private array $snapshot = [];

    private ?string $trashed = null;

    /** @var list<ChangeLogField> */
    private array $fields = [];

    /** @var list<string> the model's declared secrets */
    private array $secrets = [];

    /** @param  Closure(mixed): bool  $ability */
    private function __construct(
        public readonly string $type,
        public readonly string $title,
        public readonly string $table,
        private readonly Closure $ability,
    ) {}

    /**
     * Entries of morph name `$type`, titled `$title` (`"<title> #<id>"`), whose records live in
     * `$table` (key column `id`), for actors `$ability` lets through. Without {@see reach()} no
     * record is in reach (write `Reach::all()` for the bypass). A soft-deleted record counts as
     * gone only once {@see softDeletes()} names its column ({@see model()} reads it).
     *
     * @param  Closure(mixed): bool  $ability
     *
     * @throws InvalidArgumentException
     */
    public static function make(string $type, string $title, string $table, Closure $ability): self
    {
        return new self(
            Check::name($type, 'change-log subject'),
            Check::title($title, 'change-log subject title'),
            Check::name($table, 'change-log subject table'),
            $ability,
        );
    }

    /**
     * The subject of a model that uses `HasChangeLog`: its morph name from `#[ChangeLogged]`, its
     * table and key, its soft-delete column, its scope snapshot (`scope:`) and its declared
     * secrets (a field of such a name is always masked). Add the shown fields with
     * {@see field()}.
     *
     * @param  class-string<Model>  $model
     * @param  Closure(mixed): bool  $ability
     *
     * @throws InvalidArgumentException when the model carries no valid declaration
     */
    public static function model(string $model, string $title, Closure $ability): self
    {
        $declaration = SpatieChangeLog::declaration($model);
        $instance = new $model;
        $subject = self::make($declaration->subject, $title, $instance->getTable(), $ability)->key($instance->getKeyName());
        $trashed = in_array(SoftDeletes::class, class_uses_recursive($model), true) && method_exists($instance, 'getDeletedAtColumn')
            ? $instance->getDeletedAtColumn()
            : null;
        if (is_string($trashed)) {
            $subject->softDeletes($trashed);
        }
        if ($declaration->scope !== []) {
            $subject->snapshot(...$declaration->scope);
        }
        $subject->secrets = $declaration->secret;

        return $subject;
    }

    /**
     * The key column, `id` by default.
     *
     * @throws InvalidArgumentException
     */
    public function key(string|BackedEnum $column): self
    {
        $this->key = Check::name(Name::of($column), 'change-log subject key column');

        return $this;
    }

    /**
     * The actor's row scope of the subject's table: the same scope as its own list. Without it
     * no record is in reach.
     *
     * @param  Closure(mixed): Reach  $reach
     */
    public function reach(Closure $reach): self
    {
        $this->reach = $reach;

        return $this;
    }

    /**
     * The scope columns written into `properties.xitekit.scope` (D249 item 7.3): an entry of a
     * record that is gone shows when each of them equals the value the reach compares it with.
     *
     * @throws InvalidArgumentException
     */
    public function snapshot(string|BackedEnum ...$columns): self
    {
        $this->snapshot = array_map(static fn (string $column): string => Check::name($column, 'change-log snapshot column'), Name::all($columns));

        return $this;
    }

    /**
     * The soft-delete column: a record with it set counts as gone.
     *
     * @throws InvalidArgumentException
     */
    public function softDeletes(string|BackedEnum $column = 'deleted_at'): self
    {
        $this->trashed = Check::name(Name::of($column), 'change-log soft-delete column');

        return $this;
    }

    /**
     * Add fields; they show in this order. A later field of the same name replaces the earlier
     * one in its place.
     */
    public function field(ChangeLogField ...$fields): self
    {
        foreach ($fields as $field) {
            $at = array_find_key($this->fields, static fn (ChangeLogField $known): bool => $known->name === $field->name);
            if ($at === null) {
                $this->fields[] = $field;
            } else {
                $this->fields[$at] = $field;
            }
        }

        return $this;
    }

    /** @internal */
    public function allows(mixed $actor): bool
    {
        return ($this->ability)($actor) === true;
    }

    /** @internal */
    public function reachOf(mixed $actor): Reach
    {
        $reach = $this->reach === null ? null : ($this->reach)($actor);

        return $reach instanceof Reach ? $reach : Reach::none();
    }

    /** @internal */
    public function keyColumn(): string
    {
        return $this->key;
    }

    /**
     * @internal
     *
     * @return list<string>
     */
    public function snapshotColumns(): array
    {
        return $this->snapshot;
    }

    /** @internal */
    public function masks(ChangeLogField $field): bool
    {
        return in_array($field->name, $this->secrets, true);
    }

    /** @internal */
    public function trashedColumn(): ?string
    {
        return $this->trashed;
    }

    /**
     * @internal
     *
     * @return list<ChangeLogField>
     */
    public function fields(): array
    {
        return $this->fields;
    }
}
