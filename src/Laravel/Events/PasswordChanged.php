<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Events;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * An actor's password changed: by `PasswordChange` (`$byReset` false, the actor proved the
 * current one) or by a reset link (`$byReset` true). Listen to revoke what the old password
 * vouched for, such as remembered two-factor devices (D76 item 5).
 */
final readonly class PasswordChanged
{
    public function __construct(public Authenticatable $user, public bool $byReset) {}
}
