<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\TwoFactor;

use Xite\Xitekit\Core\Auth\TotpSecret;

/** An actor's confirmed two-factor enrollment: the secret and how many recovery codes are left. */
final readonly class Enrollment
{
    public function __construct(public TotpSecret $secret, public int $recoveryCodesLeft) {}
}
