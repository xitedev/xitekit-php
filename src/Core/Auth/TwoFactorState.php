<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use InvalidArgumentException;

/**
 * The actor's two-factor state on a `profile.twofactor` form (D76), with the actions the server
 * offers now (an action the policy forbids is absent). The TOTP secret, a pending setup and the
 * recovery codes are never part of it.
 */
final readonly class TwoFactorState
{
    /** @param list<TwoFactorAction> $actions */
    private function __construct(public TwoFactorStatus $status, private array $actions, private ?int $recoveryCodesLeft) {}

    /** Disabled: offers `enable`. */
    public static function disabled(): self
    {
        return new self(TwoFactorStatus::Disabled, [TwoFactorAction::Enable], null);
    }

    /** Disabled for an actor who may not enable it now: offers nothing. */
    public static function disabledWithoutActions(): self
    {
        return new self(TwoFactorStatus::Disabled, [], null);
    }

    /**
     * Enabled with `$codesLeft` unused recovery codes (0 to 16): offers `regenerate` when
     * `$mayRegenerate`, and `disable` unless the actor must use two-factor.
     */
    public static function enabled(int $codesLeft, bool $mayDisable, bool $mayRegenerate = true): self
    {
        if ($codesLeft < 0 || $codesLeft > RecoveryCodes::MAX) {
            throw new InvalidArgumentException('`twoFactor.recoveryCodesLeft` is 0 to '.RecoveryCodes::MAX.' (D76)');
        }
        $actions = [];
        if ($mayDisable) {
            $actions[] = TwoFactorAction::Disable;
        }
        if ($mayRegenerate) {
            $actions[] = TwoFactorAction::Regenerate;
        }

        return new self(TwoFactorStatus::Enabled, $actions, $codesLeft);
    }

    public function offers(TwoFactorAction $action): bool
    {
        return in_array($action, $this->actions, true);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $wire = ['status' => $this->status->value, 'actions' => array_map(static fn (TwoFactorAction $action): string => $action->value, $this->actions)];
        if ($this->recoveryCodesLeft !== null) {
            $wire['recoveryCodesLeft'] = $this->recoveryCodesLeft;
        }

        return $wire;
    }
}
