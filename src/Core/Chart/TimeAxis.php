<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Chart;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use Xite\Xitekit\Core\Validate;

/**
 * A time axis: evenly spaced buckets, one label each (D78 item 4). Date buckets are calendar
 * dates the application already cut in its own or the actor's zone; a bucket's label is its
 * first day (weeks start on Monday). Hour buckets are UTC instants on the hour.
 */
final readonly class TimeAxis
{
    /** @param list<string> $labels */
    private function __construct(public XType $xType, public XUnit $unit, public array $labels) {}

    /** @throws InvalidArgumentException */
    public static function days(string $from, string $to): self
    {
        return self::dates($from, $to, XUnit::Day);
    }

    /** @throws InvalidArgumentException */
    public static function weeks(string $from, string $to): self
    {
        return self::dates($from, $to, XUnit::Week);
    }

    /** @throws InvalidArgumentException */
    public static function months(string $from, string $to): self
    {
        return self::dates($from, $to, XUnit::Month);
    }

    /** @throws InvalidArgumentException */
    public static function quarters(string $from, string $to): self
    {
        return self::dates($from, $to, XUnit::Quarter);
    }

    /** @throws InvalidArgumentException */
    public static function years(string $from, string $to): self
    {
        return self::dates($from, $to, XUnit::Year);
    }

    /**
     * Hour buckets between two UTC instants `YYYY-MM-DDTHH:MM:SSZ`.
     *
     * @throws InvalidArgumentException
     */
    public static function hours(string $from, string $to): self
    {
        $start = self::hourOf($from);
        $end = self::hourOf($to);
        if ($start === null || $end === null) {
            throw new InvalidArgumentException('an hour axis takes UTC instants `YYYY-MM-DDTHH:MM:SSZ`');
        }
        if ($start > $end) {
            throw new InvalidArgumentException("time axis from {$from} is after to {$to}");
        }
        $hours = intdiv($end->getTimestamp() - $start->getTimestamp(), 3600);
        if ($hours >= ChartData::MAX_LABELS) {
            throw new InvalidArgumentException("time axis {$from}..{$to} has more than ".ChartData::MAX_LABELS.' hour buckets');
        }
        $labels = [];
        for ($at = $start, $i = 0; $i <= $hours; $i++, $at = $at->modify('+1 hour')) {
            $labels[] = $at->format('Y-m-d\TH:00:00\Z');
        }

        return new self(XType::Datetime, XUnit::Hour, $labels);
    }

    /**
     * The label of the bucket `$at` falls in: a date `YYYY-MM-DD` on a date axis, a UTC instant
     * on an hour axis.
     *
     * @throws InvalidArgumentException for a point of the other kind or a malformed one
     */
    public function bucketOf(string|DateTimeInterface $at): string
    {
        if ($this->xType === XType::Datetime) {
            $hour = $at instanceof DateTimeInterface
                ? DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone('UTC'))
                : self::hourOf($at);
            if ($hour === null) {
                throw new InvalidArgumentException('an hour axis takes UTC instants `YYYY-MM-DDTHH:MM:SSZ`');
            }

            return $hour->format('Y-m-d\TH:00:00\Z');
        }
        if ($at instanceof DateTimeInterface) {
            // The application already cut the date in the zone it means: its calendar day counts.
            $at = $at->format('Y-m-d');
        }
        if (! Validate::date($at)) {
            throw new InvalidArgumentException('a date axis takes dates `YYYY-MM-DD`, not instants');
        }

        return self::bucketStart(self::date($at), $this->unit)->format('Y-m-d');
    }

    private static function dates(string $from, string $to, XUnit $unit): self
    {
        if (! Validate::date($from) || ! Validate::date($to)) {
            throw new InvalidArgumentException('a date axis takes dates `YYYY-MM-DD`');
        }
        if ($from > $to) {
            throw new InvalidArgumentException("time axis from {$from} is after to {$to}");
        }
        $first = self::bucketStart(self::date($from), $unit);
        if ((int) $first->format('Y') < 1) {
            throw new InvalidArgumentException("time axis from {$from} starts before year 1");
        }
        $last = self::bucketStart(self::date($to), $unit);
        $labels = [];
        for ($at = $first; $at <= $last; $at = self::next($at, $unit)) {
            if (count($labels) === ChartData::MAX_LABELS) {
                throw new InvalidArgumentException("time axis {$from}..{$to} has more than ".ChartData::MAX_LABELS." {$unit->value} buckets");
            }
            if ((int) $at->format('Y') > 9999) {
                break;
            }
            $labels[] = $at->format('Y-m-d');
        }

        return new self(XType::Date, $unit, $labels);
    }

    private static function date(string $text): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $text, new DateTimeZone('UTC'));
        assert($date instanceof DateTimeImmutable);

        return $date;
    }

    private static function hourOf(string $instant): ?DateTimeImmutable
    {
        if (! Validate::instant($instant)) {
            return null;
        }
        $hour = DateTimeImmutable::createFromFormat('!Y-m-d\TH', substr($instant, 0, 13), new DateTimeZone('UTC'));

        return $hour === false ? null : $hour;
    }

    private static function bucketStart(DateTimeImmutable $date, XUnit $unit): DateTimeImmutable
    {
        $year = (int) $date->format('Y');
        $month = (int) $date->format('n');

        return match ($unit) {
            XUnit::Week => $date->modify('-'.((int) $date->format('N') - 1).' days'),
            XUnit::Month => $date->setDate($year, $month, 1),
            XUnit::Quarter => $date->setDate($year, intdiv($month - 1, 3) * 3 + 1, 1),
            XUnit::Year => $date->setDate($year, 1, 1),
            XUnit::Day, XUnit::Hour => $date,
        };
    }

    private static function next(DateTimeImmutable $date, XUnit $unit): DateTimeImmutable
    {
        return match ($unit) {
            XUnit::Day, XUnit::Hour => $date->modify('+1 day'),
            XUnit::Week => $date->modify('+7 days'),
            XUnit::Month => $date->modify('+1 month'),
            XUnit::Quarter => $date->modify('+3 months'),
            XUnit::Year => $date->modify('+1 year'),
        };
    }
}
