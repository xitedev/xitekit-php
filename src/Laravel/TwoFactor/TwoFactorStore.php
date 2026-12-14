<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\TwoFactor;

use Illuminate\Contracts\Auth\Authenticatable;
use Xite\Xitekit\Core\Auth\TotpSecret;

/**
 * Where an application keeps two-factor authentication (D76 item 1): the confirmed secret, the
 * last accepted TOTP step, the recovery-code hashes and the remembered devices.
 * {@see DatabaseTwoFactorStore} keeps them in the package's tables.
 *
 * Every method that changes state is atomic on its own: {@see self::acceptStep()} is one
 * conditional update and {@see self::consumeRecoveryCode()} one conditional delete, so two
 * concurrent submits of one code never both pass.
 */
interface TwoFactorStore
{
    /** The actor's confirmed enrollment, or null. */
    public function enrollment(Authenticatable $user): ?Enrollment;

    /**
     * Turn two-factor on: store the secret (encrypted), `$acceptedStep` as the last accepted
     * step and the recovery hashes, replacing anything stored before; forget remembered devices.
     *
     * @param  list<string>  $recoveryHashes
     */
    public function enable(Authenticatable $user, TotpSecret $secret, int $acceptedStep, array $recoveryHashes): void;

    /** Turn two-factor off: forget the secret, the last step, the recovery hashes and the devices. */
    public function disable(Authenticatable $user): void;

    /** Record `$step` as the last accepted step when it is after the stored one; false when not (a replay). */
    public function acceptStep(Authenticatable $user, int $step): bool;

    /**
     * Delete the one recovery hash among `$candidates` (one code under the current and previous
     * application keys); true when one was deleted.
     *
     * @param  list<string>  $candidates
     */
    public function consumeRecoveryCode(Authenticatable $user, array $candidates): bool;

    /**
     * Replace every recovery hash of the actor with `$hashes`.
     *
     * @param  list<string>  $hashes
     */
    public function replaceRecoveryCodes(Authenticatable $user, array $hashes): void;

    /** Keep a remembered device's token hash until `$expiresAt` (Unix seconds). */
    public function rememberDevice(Authenticatable $user, string $tokenHash, int $expiresAt): void;

    /** Whether `$tokenHash` is a remembered device of the actor that has not expired. */
    public function deviceRemembered(Authenticatable $user, string $tokenHash): bool;

    /** Forget every remembered device of the actor. */
    public function forgetDevices(Authenticatable $user): void;
}
