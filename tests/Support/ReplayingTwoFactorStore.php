<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Xite\Xitekit\Core\Auth\TotpSecret;
use Xite\Xitekit\Laravel\TwoFactor\Enrollment;
use Xite\Xitekit\Laravel\TwoFactor\TwoFactorStore;

/** A faulty store that takes any TOTP step again (no replay check), for the `code-replay` control. */
final readonly class ReplayingTwoFactorStore implements TwoFactorStore
{
    public function __construct(private TwoFactorStore $store) {}

    public function enrollment(Authenticatable $user): ?Enrollment
    {
        return $this->store->enrollment($user);
    }

    public function enable(Authenticatable $user, TotpSecret $secret, int $acceptedStep, array $recoveryHashes): void
    {
        $this->store->enable($user, $secret, $acceptedStep, $recoveryHashes);
    }

    public function disable(Authenticatable $user): void
    {
        $this->store->disable($user);
    }

    public function acceptStep(Authenticatable $user, int $step): bool
    {
        $this->store->acceptStep($user, $step);

        return true;
    }

    public function consumeRecoveryCode(Authenticatable $user, array $candidates): bool
    {
        return $this->store->consumeRecoveryCode($user, $candidates);
    }

    public function replaceRecoveryCodes(Authenticatable $user, array $hashes): void
    {
        $this->store->replaceRecoveryCodes($user, $hashes);
    }

    public function rememberDevice(Authenticatable $user, string $tokenHash, int $expiresAt): void
    {
        $this->store->rememberDevice($user, $tokenHash, $expiresAt);
    }

    public function deviceRemembered(Authenticatable $user, string $tokenHash): bool
    {
        return $this->store->deviceRemembered($user, $tokenHash);
    }

    public function forgetDevices(Authenticatable $user): void
    {
        $this->store->forgetDevices($user);
    }
}
