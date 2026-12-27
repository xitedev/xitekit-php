<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Spatie;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use JsonException;
use LogicException;
use ReflectionClass;
use Spatie\Activitylog\Support\ActivityLogger;
use Spatie\Activitylog\Support\CauserResolver;
use stdClass;
use Xite\Xitekit\Core\ChangeLog\ChangeLog as Rules;
use Xite\Xitekit\Core\Validate;
use Xite\Xitekit\Laravel\ChangeLog\Origins;

/**
 * Change-log writes (D249 items 1 to 5) through spatie/laravel-activitylog v5: one row of its
 * `activity_log` table per write of a {@see HasChangeLog} model, inside the write's
 * transaction. What a row holds: the attributes that changed (all of them on `created` and
 * `deleted`) without `created_at` and `updated_at`; no value of a secret attribute in any
 * form, only its name in `properties.xitekit.secretChanged`; no attribute whose value is not
 * a JSON scalar unless the declaration names it under `json`; the origin of {@see Origins}
 * and the scope snapshot of the declaration.
 *
 * Writes that bypass the model (query builder updates, raw SQL) write nothing: log them with
 * {@see self::record()}, which applies the same rules and is the only way to write an
 * application's own event (D250).
 */
final class ChangeLog
{
    private const array TIMESTAMPS = ['created_at', 'updated_at'];

    private const int SAFE_INTEGER = 9007199254740991;

    private const array EVENTS = ['created', 'updated', 'deleted'];

    /** @var array<class-string<Model>, ChangeLogged> */
    private static array $declarations = [];

    /** True while {@see self::record()} writes its own, already prepared row. */
    private static bool $recording = false;

    private function __construct() {}

    /**
     * The declaration of `$model`'s class, checked once: the attribute is present and its
     * subject is the class's morph name in `Relation::morphMap()`.
     *
     * @param  class-string<Model>  $model
     *
     * @throws LogicException
     */
    public static function declaration(string $model): ChangeLogged
    {
        if (isset(self::$declarations[$model])) {
            return self::$declarations[$model];
        }
        $attributes = new ReflectionClass($model)->getAttributes(ChangeLogged::class);
        if ($attributes === []) {
            throw new LogicException("{$model} uses HasChangeLog without #[ChangeLogged(subject: ...)]");
        }
        $declaration = $attributes[0]->newInstance();
        // The first alias of the class is the name Eloquent stores (`getMorphClass()`).
        if (array_search($model, Relation::morphMap(), true) !== $declaration->subject) {
            throw new LogicException("change-log subject `{$declaration->subject}` of {$model} is not its morph name in Relation::morphMap()");
        }

        return self::$declarations[$model] = $declaration;
    }

    /**
     * The before-logging hook of a {@see HasChangeLog} model: secrets and undeclared
     * non-scalars out, origin and scope in.
     *
     * @internal
     *
     * @throws JsonException
     */
    public static function prepare(Model $model, Model $activity, string $event): void
    {
        if (self::$recording) {
            return;
        }
        self::refuseBuffering();
        if (! in_array($event, self::EVENTS, true)) {
            throw new LogicException("change-log event `{$event}` is not created, updated or deleted");
        }
        $declaration = self::declaration($model::class);
        self::checkLog($declaration);
        // The spec's description is the event: a placeholder (`:subject.x`) could carry a secret.
        $activity->setAttribute('description', $event);
        self::checkCauser($activity);
        $changes = self::members($activity->getAttribute('attribute_changes'));
        $secretChanged = self::clean($changes, $event, self::secretOf($model, $declaration), $declaration->json);
        $activity->setAttribute('attribute_changes', collect(self::objects($changes)));
        $properties = self::members($activity->getAttribute('properties'));
        $properties['xitekit'] = self::xitekit($secretChanged, self::scopeOf($model, $declaration));
        $activity->setAttribute('properties', collect($properties));
    }

    /**
     * Whether spatie's `updated` changes of `$model` hold nothing to log once cleaned: no
     * logged attribute and no secret changed (D249 item 1).
     *
     * @internal
     *
     * @param  array<string, mixed>  $changes
     *
     * @throws JsonException
     */
    public static function emptyUpdate(Model $model, array $changes): bool
    {
        if (! array_key_exists('old', $changes) || ! array_key_exists('attributes', $changes)) {
            return false;
        }
        $declaration = self::declaration($model::class);
        $secretChanged = self::clean($changes, 'updated', self::secretOf($model, $declaration), $declaration->json);

        return $secretChanged === [] && $changes['old'] === [] && $changes['attributes'] === [];
    }

    /**
     * `$changes` with an empty side as a JSON object, never `[]`.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function objects(array $changes): array
    {
        return array_map(static fn (mixed $side): mixed => $side === [] ? new stdClass : $side, $changes);
    }

    /** @return array<string, mixed> */
    private static function members(mixed $value): array
    {
        $value = $value instanceof Collection ? $value->all() : $value;
        $members = [];
        foreach (is_array($value) ? $value : [] as $name => $member) {
            $members[(string) $name] = $member;
        }

        return $members;
    }

    /**
     * Logs a write that bypassed the model by the rules of `$model`'s declaration: `$old` and
     * `$new` are the record's attributes before and after (`created`: `$old` empty;
     * `deleted`: `$new` empty). Only changed attributes are kept on `updated`; nothing is
     * written when none changed. Any other `$event` is the application's own (D250): a name
     * like `published`, stored with the sides it has, or a note with none. Call it inside the
     * write's transaction.
     *
     * @param  class-string<Model>  $model
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  array<string, int|string>  $scope
     *
     * @throws InvalidArgumentException|JsonException|LogicException
     */
    public static function record(string $model, int|string $key, string $event, array $old, array $new, array $scope = []): ?Model
    {
        $own = ! in_array($event, self::EVENTS, true);
        if ($own && ! Rules::ownName($event)) {
            throw new InvalidArgumentException("change log: the event name `{$event}` is not lower-case letters, digits and `_`, starting with a letter, at most 64 characters (D250)");
        }
        self::refuseBuffering();
        $declaration = self::declaration($model);
        self::checkLog($declaration);
        $skip = [...self::TIMESTAMPS, ...$declaration->ignore];
        $before = array_diff_key($old, array_flip($skip));
        $after = array_diff_key($new, array_flip($skip));
        if ($event === 'updated') {
            $after = array_filter($after, static fn (mixed $value, string $name): bool => ! array_key_exists($name, $before) || $before[$name] !== $value, ARRAY_FILTER_USE_BOTH);
            $before = array_intersect_key($before, $after);
            if ($after === []) {
                return null;
            }
        }
        $changes = [];
        if ($event !== 'created') {
            $changes['old'] = $before;
        }
        if ($event !== 'deleted') {
            $changes['attributes'] = $after;
        }
        $instance = new $model;
        $secretChanged = self::clean($changes, $event, self::secretOf($instance, $declaration), $declaration->json);
        if ($event === 'updated' && $secretChanged === [] && $changes['old'] === [] && $changes['attributes'] === []) {
            return null;
        }
        if ($own) {
            foreach (['old', 'attributes'] as $side) {
                if (($changes[$side] ?? null) === []) {
                    unset($changes[$side]);
                }
            }
        }
        foreach ($scope as $name => $value) {
            Validate::name($name) || throw new InvalidArgumentException("change-log scope `{$name}` is not a name");
            self::scopeValue($value) || throw new InvalidArgumentException("change-log scope `{$name}` is not a safe integer or text up to 255 characters");
        }
        self::$recording = true;
        try {
            $logger = app(ActivityLogger::class)->event($event);
            if ($declaration->log !== null) {
                $logger = $logger->inLog($declaration->log);
            }
            $activity = $logger
                ->withChanges(self::objects($changes))
                ->withProperties(['xitekit' => self::xitekit($secretChanged, $scope)])
                ->tap(static function (Model $activity) use ($declaration, $key, $event): void {
                    $activity->setAttribute('subject_type', $declaration->subject);
                    $activity->setAttribute('subject_id', $key);
                    $activity->setAttribute('description', $event);
                    self::checkCauser($activity);
                })
                ->log($event);
            if ($own && $changes === [] && $activity instanceof Model) {
                $activity->getConnection()->table($activity->getTable())
                    ->where($activity->getKeyName(), $activity->getKey())
                    ->update(['attribute_changes' => '{}']);
            }
        } finally {
            self::$recording = false;
        }

        return $activity instanceof Model ? $activity : null;
    }

    /**
     * Runs `$run` with `$user` as the causer of the rows it writes (the MCP server's token
     * user, D249 item 5). Without spatie/laravel-activitylog, or for a user that is not a
     * model, it just runs `$run`.
     *
     * @template T
     *
     * @param  Closure(): T  $run
     * @return T
     */
    public static function withCauser(Authenticatable $user, Closure $run): mixed
    {
        if (! class_exists(CauserResolver::class) || ! $user instanceof Model) {
            return $run();
        }

        return app(CauserResolver::class)->withCauser($user, $run);
    }

    /**
     * The log options' exceptions of `$model`.
     *
     * @internal
     *
     * @return list<string>
     */
    public static function ignored(ChangeLogged $declaration): array
    {
        return [...self::TIMESTAMPS, ...$declaration->ignore];
    }

    /**
     * D249 item 3 on `$changes` (`{attributes?, old?}`): drops secret and non-loggable values
     * and returns the names of the secret attributes that changed (or, on `created` and
     * `deleted`, are not null), sorted.
     *
     * @param  array<string, mixed>  $changes
     * @param  list<string>  $secret
     * @param  list<string>  $json
     * @return list<string>
     *
     * @throws JsonException
     */
    private static function clean(array &$changes, string $event, array $secret, array $json): array
    {
        $isSecret = static fn (string $name): bool => in_array($name, $secret, true) || Rules::secret($name);
        $old = is_array($changes['old'] ?? null) ? $changes['old'] : [];
        $new = is_array($changes['attributes'] ?? null) ? $changes['attributes'] : [];
        $changed = [];
        foreach (array_unique([...array_map(strval(...), array_keys($old)), ...array_map(strval(...), array_keys($new))]) as $name) {
            if (! $isSecret($name)) {
                continue;
            }
            $before = $old[$name] ?? null;
            $after = $new[$name] ?? null;
            $logged = $event === 'updated' ? $before !== $after : ($before !== null || $after !== null);
            if ($logged && Validate::name($name)) {
                $changed[] = $name;
            }
        }
        // An undeclared attribute that is not a JSON scalar on either side is left out on both.
        $unloggable = [];
        foreach ([$old, $new] as $values) {
            foreach ($values as $name => $value) {
                if (! self::scalar($value) && ! in_array((string) $name, $json, true)) {
                    $unloggable[(string) $name] = true;
                }
            }
        }
        foreach (['old', 'attributes'] as $side) {
            if (! is_array($changes[$side] ?? null)) {
                continue;
            }
            $kept = [];
            foreach ($changes[$side] as $name => $value) {
                $name = (string) $name;
                if ($isSecret($name) || isset($unloggable[$name]) || ! Validate::name($name)) {
                    continue;
                }
                if (in_array($name, $json, true)) {
                    if ($value === null) {
                        $kept[$name] = null;

                        continue;
                    }
                    // A declared JSON attribute may arrive as its text: parse it, so its secret
                    // members are dropped too; text that is not JSON is not logged.
                    if (is_string($value)) {
                        try {
                            $value = json_decode($value, false, 512, JSON_THROW_ON_ERROR);
                        } catch (JsonException) {
                            continue;
                        }
                    }
                    try {
                        $kept[$name] = Rules::storedJson($value);
                    } catch (JsonException) {
                        // A value with no JSON form is not logged; the write goes on.
                    }
                } elseif (self::scalar($value)) {
                    $kept[$name] = $value;
                }
            }
            $changes[$side] = $kept;
        }
        sort($changed, SORT_STRING);

        return $changed;
    }

    private static function scopeValue(mixed $value): bool
    {
        return (is_int($value) && abs($value) <= self::SAFE_INTEGER) || (is_string($value) && mb_strlen($value) <= 255);
    }

    /**
     * The causer is stored by its morph name (D249 item 2): a class name would make the row
     * unreadable to the other backend.
     *
     * @throws LogicException
     */
    private static function checkCauser(Model $activity): void
    {
        $type = $activity->getAttribute('causer_type');
        if ($type !== null && (! is_string($type) || ! Validate::name($type))) {
            throw new LogicException('the change-log causer type `'.(is_string($type) ? $type : get_debug_type($type)).'` is not a morph name: map the user class in Relation::morphMap()');
        }
    }

    /**
     * @throws LogicException
     */
    private static function checkLog(ChangeLogged $declaration): void
    {
        if ($declaration->log !== null && ! Rules::ownName($declaration->log)) {
            throw new LogicException("change log: the log name `{$declaration->log}` is not lower-case letters, digits and `_`, starting with a letter, at most 64 characters (D250)");
        }
    }

    /**
     * spatie's buffer writes rows after the request, outside the write's transaction.
     *
     * @throws LogicException
     */
    private static function refuseBuffering(): void
    {
        if (config('activitylog.buffer.enabled') === true) {
            throw new LogicException('activitylog.buffer.enabled writes change-log rows outside the write\'s transaction: turn it off (D249 item 1)');
        }
    }

    private static function scalar(mixed $value): bool
    {
        return $value === null || is_bool($value) || is_string($value)
            || (is_int($value) && abs($value) <= self::SAFE_INTEGER)
            || (is_float($value) && is_finite($value));
    }

    /**
     * Secret attributes of `$model`: declared, hidden, or behind an encrypted or `hashed` cast.
     * A custom cast or accessor that encrypts cannot be told apart: declare it `secret`.
     *
     * @return list<string>
     */
    private static function secretOf(Model $model, ChangeLogged $declaration): array
    {
        $encrypted = [];
        foreach ($model->getCasts() as $name => $cast) {
            $class = explode(':', $cast, 2)[0];
            if (str_starts_with($cast, 'encrypted') || $cast === 'hashed' || in_array($class, [AsEncryptedArrayObject::class, AsEncryptedCollection::class], true)) {
                $encrypted[] = (string) $name;
            }
        }

        return array_values(array_unique([...$declaration->secret, ...array_map(strval(...), $model->getHidden()), ...$encrypted]));
    }

    /**
     * @return array<string, int|string>
     *
     * @throws LogicException for a scope attribute that is not a safe integer or short text
     */
    private static function scopeOf(Model $model, ChangeLogged $declaration): array
    {
        $scope = [];
        foreach ($declaration->scope as $name) {
            $value = $model->getAttribute($name);
            if ((is_int($value) || is_string($value)) && self::scopeValue($value)) {
                $scope[$name] = $value;
            } elseif ($value !== null) {
                throw new LogicException("change-log scope `{$name}` of ".$model::class.' is not a safe integer or text up to 255 characters');
            }
        }

        return $scope;
    }

    /**
     * @param  list<string>  $secretChanged
     * @param  array<string, int|string>  $scope
     * @return array<string, mixed>
     */
    private static function xitekit(array $secretChanged, array $scope): array
    {
        $xitekit = ['v' => 1, 'origin' => Origins::current()->value];
        if ($secretChanged !== []) {
            $xitekit['secretChanged'] = $secretChanged;
        }
        if ($scope !== []) {
            $xitekit['scope'] = $scope;
        }

        return $xitekit;
    }
}
