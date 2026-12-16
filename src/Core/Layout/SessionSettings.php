<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

use InvalidArgumentException;

/**
 * `xk.session` (D244): the idle lifetime the server enforces (`idleSeconds`, 900 to 86400) and
 * how long before its end the renderer warns (`warnSeconds`, 30 to 600; the renderer's default
 * is 120). Send it only where the server really ends idle sessions after that lifetime, and only
 * to renderers pinned on spec 1.6.0 or later: {@see SharedProps} drops it unless a user is signed
 * in on an `app` page.
 */
final class SessionSettings
{
    public const int MIN_IDLE = 900;

    public const int MAX_IDLE = 86400;

    public const int MIN_WARN = 30;

    public const int MAX_WARN = 600;

    private function __construct(public readonly int $idleSeconds, public readonly ?int $warnSeconds) {}

    public static function make(int $idleSeconds, ?int $warnSeconds = null): self
    {
        if (! self::admits($idleSeconds, $warnSeconds)) {
            throw new InvalidArgumentException('xk.session needs idleSeconds from 900 to 86400 and warnSeconds from 30 to 600 (D244)');
        }

        return new self($idleSeconds, $warnSeconds);
    }

    /** Whether the contract admits this window and warning lead. */
    public static function admits(int $idleSeconds, ?int $warnSeconds = null): bool
    {
        return $idleSeconds >= self::MIN_IDLE && $idleSeconds <= self::MAX_IDLE
            && ($warnSeconds === null || ($warnSeconds >= self::MIN_WARN && $warnSeconds <= self::MAX_WARN));
    }

    /** @return array{idleSeconds: int, warnSeconds?: int} */
    public function toArray(): array
    {
        return $this->warnSeconds === null
            ? ['idleSeconds' => $this->idleSeconds]
            : ['idleSeconds' => $this->idleSeconds, 'warnSeconds' => $this->warnSeconds];
    }
}
