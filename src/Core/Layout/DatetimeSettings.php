<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

use InvalidArgumentException;
use Xite\Xitekit\Core\Validate;

/**
 * `xk.datetime` (D88, D252): the time zone, hour cycle, date style and formatting locale the
 * renderer shows dates and instants in. Instants stay UTC on the wire. The zone is checked for
 * shape only: validate it against the tz database before storing an actor's choice. Take
 * `locale` from the actor's stored setting or the app default, never from a request parameter.
 */
final class DatetimeSettings
{
    private ?string $timeZone = null;

    private ?HourCycle $hourCycle = null;

    private ?DateStyle $dateStyle = null;

    private ?string $locale = null;

    public static function make(): self
    {
        return new self;
    }

    public function timeZone(string $zone): self
    {
        if (! self::isTimeZoneName($zone)) {
            throw new InvalidArgumentException("`{$zone}` is not a time zone name (D88)");
        }
        $this->timeZone = $zone;

        return $this;
    }

    public function hourCycle(HourCycle $cycle): self
    {
        $this->hourCycle = $cycle;

        return $this;
    }

    public function dateStyle(DateStyle $style): self
    {
        $this->dateStyle = $style;

        return $this;
    }

    /**
     * D252: the locale whose conventions format dates and times (`uk`, `en-GB`), apart from
     * the interface language. Absent: `xk.locale`.
     */
    public function locale(string $locale): self
    {
        if (! Validate::locale($locale)) {
            throw new InvalidArgumentException("`{$locale}` is not a locale (D252)");
        }
        $this->locale = $locale;

        return $this;
    }

    /** `^(UTC|[A-Za-z][A-Za-z0-9_+-]*(/[A-Za-z0-9_+-]+){1,2})$`, at most 64 characters. */
    public static function isTimeZoneName(string $zone): bool
    {
        return strlen($zone) <= 64
            && preg_match('~^(UTC|[A-Za-z][A-Za-z0-9_+-]*(/[A-Za-z0-9_+-]+){1,2})$~D', $zone) === 1;
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return array_filter([
            'timeZone' => $this->timeZone,
            'hourCycle' => $this->hourCycle?->value,
            'dateStyle' => $this->dateStyle?->value,
            'locale' => $this->locale,
        ], static fn (?string $value): bool => $value !== null);
    }
}
