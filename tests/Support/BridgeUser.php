<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Foundation\Auth\User;
use Spatie\Permission\Traits\HasRoles;

/** A user of the spatie permission bridge tests. */
final class BridgeUser extends User
{
    use HasRoles;

    public $timestamps = false;

    protected $table = 'bridge_users';

    protected $guarded = [];

    protected string $guard_name = 'web';
}
