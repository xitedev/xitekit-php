<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Support\Str;

/**
 * The account of a submitted email, as the auth flows find it: by the lowercased email, and only
 * when the stored email equals it in more than a collation's sense (one that folds accents or
 * widths finds another spelling's account, which never counts).
 *
 * @internal
 */
final class AccountLookup
{
    private function __construct() {}

    public static function find(UserProvider $provider, string $email): ?Authenticatable
    {
        return self::same($provider->retrieveByCredentials(['email' => Str::lower($email)]), $email);
    }

    /**
     * `$user` when its stored email is `$email` but for letter case.
     *
     * @template T of object
     *
     * @param  T|null  $user
     * @return T|null
     */
    public static function same(?object $user, string $email): ?object
    {
        $found = $user === null ? null : data_get($user, 'email');

        return $user !== null && is_string($found) && hash_equals(Str::lower($found), Str::lower($email)) ? $user : null;
    }
}
