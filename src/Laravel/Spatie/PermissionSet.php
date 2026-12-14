<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Spatie;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Spatie\Permission\Contracts\Wildcard;
use Spatie\Permission\Exceptions\WildcardPermissionNotProperlyFormatted;
use Spatie\Permission\Guard;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Traits\HasPermissions;
use Xite\Xitekit\Core\Access\Permissions;

/**
 * The permissions a `spatie/laravel-permission` subject holds, as {@see Permissions} for
 * `can()` on menus, columns, commands and fields. Install the library yourself: it is suggested,
 * not required.
 *
 * With teams on, set the current team (`setPermissionsTeamId()`) **after** your own membership
 * check, before {@see load()}: the set holds what the subject has in that team, read once, and
 * keeps it when the team changes later. Never take the team id from the request as it is.
 *
 * ```php
 * setPermissionsTeamId($membership->team_id); // a membership the application checked
 * $menu = Menu::make()->item(...)->authorize(PermissionSet::load($request->user()));
 * ```
 *
 * The registrar's `Gate::before` callbacks (a super admin) run only through `can()`, so
 * {@see load()} does not apply them: use {@see allowAll()} when your own super-admin check
 * passes, or {@see viaGate()}, which asks `can()` for each listed code in the current team.
 */
final class PermissionSet implements Permissions
{
    /**
     * @param  array<string, true>|null  $names  null allows every code
     * @param  array<array-key, mixed>|null  $index  the wildcard index of the subject's guard, when wildcards are on
     */
    private function __construct(
        private readonly ?array $names,
        private readonly ?array $index = null,
        private readonly ?Wildcard $wildcard = null,
        private readonly string $guard = '',
    ) {}

    /**
     * Every permission `$user` holds in `$guard` (its default guard with null) and the current
     * team, direct and through roles, read now.
     *
     * Without wildcards a code must match a held name exactly, as spatie's `checkPermissionTo()`
     * does. With `enable_wildcard_permission`, a held name such as `posts.*` or
     * `posts.edit,delete` covers the codes it implies; a requested code the matcher refuses as
     * malformed is denied, and so is every code when a held name is malformed (spatie would fail
     * the check instead).
     *
     * @throws InvalidArgumentException for a model without spatie's `HasPermissions`
     */
    public static function load(Model $user, ?string $guard = null): self
    {
        if (! in_array(HasPermissions::class, class_uses_recursive($user), true)) {
            throw new InvalidArgumentException('PermissionSet: the model uses spatie HasRoles or HasPermissions');
        }
        $guard ??= Guard::getDefaultName($user);
        // Relations loaded under another team would answer for that team. The trait's methods are
        // called by name: they are no interface.
        $user->unsetRelation('permissions')->unsetRelation('roles');
        $wildcardClass = self::call($user, 'getWildcardClass');
        if (is_string($wildcardClass) && $wildcardClass !== '') {
            $wildcard = app($wildcardClass, ['record' => $user]);
            if (! $wildcard instanceof Wildcard) {
                throw new InvalidArgumentException('PermissionSet: the wildcard class implements spatie Wildcard');
            }
            try {
                $index = $wildcard->getIndex();
            } catch (WildcardPermissionNotProperlyFormatted) {
                return self::none();
            }

            return new self([], $index, $wildcard, $guard);
        }
        $names = [];
        $held = self::call($user, 'getAllPermissions');
        foreach (is_iterable($held) ? $held : [] as $permission) {
            if (is_object($permission) && ($permission->guard_name ?? null) === $guard && is_string($permission->name ?? null)) {
                $names[$permission->name] = true;
            }
        }

        return new self($names);
    }

    /**
     * Ask `can()` (the gate, its `before` callbacks included) for each of `$codes` and keep the
     * codes it allows. One check per code, so pass only the codes the page gates on; codes not
     * listed are denied, and so is a code the wildcard matcher refuses as malformed.
     *
     * @param  iterable<mixed>  $codes  strings; anything else is skipped
     */
    public static function viaGate(Model $user, iterable $codes): self
    {
        if (! method_exists($user, 'can')) {
            throw new InvalidArgumentException('PermissionSet: the model is Authorizable');
        }
        if (in_array(HasPermissions::class, class_uses_recursive($user), true)) {
            // Relations and the wildcard index read under another team would answer for it.
            $user->unsetRelation('permissions')->unsetRelation('roles');
            app(PermissionRegistrar::class)->forgetWildcardPermissionIndex($user);
        }
        $names = [];
        foreach ($codes as $code) {
            if (! is_string($code) || isset($names[$code])) {
                continue;
            }
            try {
                if ($user->can($code) === true) {
                    $names[$code] = true;
                }
            } catch (WildcardPermissionNotProperlyFormatted) {
            }
        }

        return new self($names);
    }

    /** A set that allows every code: for a super admin your own check has already passed. */
    public static function allowAll(): self
    {
        return new self(null);
    }

    /** A set that allows nothing, for guests. */
    public static function none(): self
    {
        return new self([]);
    }

    public function isAllowAll(): bool
    {
        return $this->names === null;
    }

    /**
     * The names held (the codes allowed, for {@see viaGate()}), sorted; empty for
     * {@see allowAll()} and with wildcards on.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $names = array_map(strval(...), array_keys($this->names ?? []));
        sort($names, SORT_STRING);

        return $names;
    }

    public function allows(string $permission): bool
    {
        if ($this->names === null) {
            return true;
        }
        if ($this->wildcard === null || $this->index === null) {
            return isset($this->names[$permission]);
        }
        try {
            return $this->wildcard->implies($permission, $this->guard, $this->index);
        } catch (WildcardPermissionNotProperlyFormatted) {
            return false;
        }
    }

    private static function call(Model $user, string $method): mixed
    {
        return $user->{$method}();
    }
}
