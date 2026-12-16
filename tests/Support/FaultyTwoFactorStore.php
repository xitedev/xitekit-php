<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Xite\Xitekit\Core\Auth\TotpSecret;
use Xite\Xitekit\Laravel\TwoFactor\DatabaseTwoFactorStore;
use Xite\Xitekit\Laravel\TwoFactor\Enrollment;
use Xite\Xitekit\Laravel\TwoFactor\TwoFactorStore;

/**
 * A faulty store for the case controls: `code-replay` takes any TOTP step again (no replay
 * check), `codes-kept` keeps the old recovery codes when a new set is made.
 */
final readonly class FaultyTwoFactorStore implements TwoFactorStore
{
    public function __construct(private TwoFactorStore $store, private string $fault) {}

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
        $accepted = $this->store->acceptStep($user, $step);

        return $this->fault === 'code-replay' || $accepted;
    }

    public function consumeRecoveryCode(Authenticatable $user, array $candidates): bool
    {
        return $this->store->consumeRecoveryCode($user, $candidates);
    }

    public function replaceRecoveryCodes(Authenticatable $user, array $hashes): void
    {
        if ($this->fault === 'codes-kept') {
            return;
        }
        $this->store->replaceRecoveryCodes($user, $hashes);
    }

    public function rememberDevice(Authenticatable $user, string $tokenHash, int $expiresAt): void
    {
        $this->store->rememberDevice($user, $tokenHash, $expiresAt);
    }

    public function deviceRemembered(Authenticatable $user, string $tokenHash): bool
    {
        // `device-no-expiry`: a store that ignores the expiry of a remembered device.
        if ($this->fault === 'device-no-expiry') {
            return DB::table(DatabaseTwoFactorStore::DEVICES)->where('token_hash', $tokenHash)->exists();
        }

        return $this->store->deviceRemembered($user, $tokenHash);
    }

    public function forgetDevices(Authenticatable $user): void
    {
        // `devices-kept`: a store that never ends remembered devices.
        if ($this->fault === 'devices-kept') {
            return;
        }
        $this->store->forgetDevices($user);
    }
}
