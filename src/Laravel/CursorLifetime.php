<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use InvalidArgumentException;

/**
 * The lifetime of a sealed cursor from its issue (D161 item 1): 1 minute to 24 hours, 60
 * minutes by default. An expired cursor is answered like a forged one: the end of an activity
 * list, an empty palette page. Within its lifetime a cursor may be used again; its age runs from
 * the answer that issued it, not from the sign-in.
 */
final readonly class CursorLifetime
{
    public const int DEFAULT_MINUTES = 60;

    /** The longest lifetime D161 allows, in minutes. */
    public const int MAX_MINUTES = 24 * 60;

    /**
     * How far in the future a cursor's issue time may be and still open: the clocks of two
     * servers behind one load balancer may differ that much. The MAC keeps a client from moving
     * the time.
     */
    public const int CLOCK_SKEW_SECONDS = 30;

    private function __construct(public int $seconds) {}

    /** @throws InvalidArgumentException for 0 minutes or more than a day (D161) */
    public static function minutes(int $minutes): self
    {
        if ($minutes < 1 || $minutes > self::MAX_MINUTES) {
            throw new InvalidArgumentException('CursorLifetime: 1 to 1440 minutes (D161)');
        }

        return new self($minutes * 60);
    }

    public static function default(): self
    {
        return self::minutes(self::DEFAULT_MINUTES);
    }

    /**
     * `$plaintext` sealed after its issue time `$now` (Unix seconds).
     *
     * @internal
     */
    public static function seal(string $key, string $aad, string $plaintext, int $now): string
    {
        return Sealing::seal($key, $aad, pack('J', $now).$plaintext);
    }

    /**
     * The plaintext of `$sealed` when it opens and was issued less than this lifetime before
     * `$now` (up to {@see CLOCK_SKEW_SECONDS} after it); null for an expired one, one from
     * further in the future and one that does not open. Every value runs one decryption.
     *
     * @internal
     */
    public function open(string $key, string $aad, string $sealed, bool $wellFormed, int $now): ?string
    {
        $opened = Sealing::open($key, $aad, $sealed, $wellFormed);
        if ($opened === null || strlen($opened) < 8) {
            return null;
        }
        $issued = unpack('J', substr($opened, 0, 8));
        if ($issued === false || ! is_int($issued[1] ?? null)) {
            return null;
        }
        $age = $now - $issued[1];

        return $age >= -self::CLOCK_SKEW_SECONDS && $age < $this->seconds ? substr($opened, 8) : null;
    }
}
