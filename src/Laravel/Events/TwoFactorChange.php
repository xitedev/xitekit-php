<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Events;

/** What changed in {@see TwoFactorChanged}. */
enum TwoFactorChange: string
{
    /** `confirm` turned two-factor on. */
    case Enabled = 'enabled';
    /** `disable` turned it off. */
    case Disabled = 'disabled';
    /** A new set of recovery codes replaced the old one. */
    case RecoveryCodesRegenerated = 'recovery_codes_regenerated';
    /** A recovery code was used. */
    case RecoveryCodeUsed = 'recovery_code_used';
    /** The per-actor throttle locked the actor's code checks: once per lockout. */
    case LockedOut = 'locked_out';
    /** A device was remembered after the challenge. */
    case DeviceRemembered = 'device_remembered';
}
