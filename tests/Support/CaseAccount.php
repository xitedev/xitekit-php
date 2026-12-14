<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Foundation\Auth\User as Authenticatable;

/** An account of an auth case: the seed's `users` table, the hash in `password_hash`. */
final class CaseAccount extends Authenticatable
{
    protected $connection = CaseApp::CONNECTION;

    protected $table = 'users';

    protected $authPasswordName = 'password_hash';

    protected $rememberTokenName = 'remember_token';

    public $timestamps = false;

    protected $hidden = ['password_hash'];
}
