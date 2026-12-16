<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Phone;

use Illuminate\Contracts\Auth\Authenticatable;
use Xite\Xitekit\Laravel\TwoFactor;

/**
 * A correct code (D109 item 2): a sign-in (sign the user in through
 * {@see TwoFactor::signIn()}, never a bare login) or the account a phone
 * sign-up created.
 */
final readonly class Verified
{
    public function __construct(public Authenticatable $user, public bool $signedUp) {}
}
