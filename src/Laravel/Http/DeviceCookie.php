<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http;

use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The remember-device cookie (D76 item 5, D138): `Secure`, `HttpOnly`, `SameSite=Lax`, `Path=/`,
 * no `Domain` (so a `__Host-` name is valid), with `Expires` and `Max-Age` read from one clock,
 * the application's. Symfony reads `Max-Age` from the system clock, which leaves the two
 * attributes disagreeing whenever the application's clock is not the system's.
 */
final class DeviceCookie extends Cookie
{
    public function __construct(string $name, string $value, int $now, int $seconds)
    {
        parent::__construct($name, $value, $now + $seconds, '/', null, true, true, false, self::SAMESITE_LAX);
    }

    public function getMaxAge(): int
    {
        return max(0, $this->getExpiresTime() - Carbon::now()->getTimestamp());
    }
}
