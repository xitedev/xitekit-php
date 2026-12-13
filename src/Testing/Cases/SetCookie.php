<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use DateTimeImmutable;
use DateTimeZone;
use Xite\Xitekit\Core\Http\Unicode;

/**
 * One `Set-Cookie` line, split as the spec's `scripts/lib.mjs` splits it: the name, the value
 * without surrounding quotes, and the attributes with lower-case names.
 *
 * @internal
 */
final readonly class SetCookie
{
    private const string MONTHS = 'Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec';

    private const string DAYS = 'Mon|Tue|Wed|Thu|Fri|Sat|Sun';

    /** @param list<array{string, ?string}> $attributes */
    private function __construct(
        public string $name,
        public string $value,
        private array $attributes,
    ) {}

    public static function parse(string $line): self
    {
        $parts = explode(';', $line);
        $pair = array_shift($parts);
        $name = '';
        $raw = '';
        if (str_contains($pair, '=')) {
            [$name, $raw] = explode('=', $pair, 2);
            $name = Unicode::trim($name);
            $raw = Unicode::trim($raw);
        }
        $value = strlen($raw) >= 2 && str_starts_with($raw, '"') && str_ends_with($raw, '"')
            ? substr($raw, 1, -1)
            : $raw;
        $attributes = [];
        foreach ($parts as $attribute) {
            if (str_contains($attribute, '=')) {
                [$key, $text] = explode('=', $attribute, 2);
                $attributes[] = [strtolower(Unicode::trim($key)), Unicode::trim($text)];
            } else {
                $attributes[] = [strtolower(Unicode::trim($attribute)), null];
            }
        }

        return new self($name, $value, $attributes);
    }

    /** @return list<?string> every value of the attribute `$key` (null when it has no `=`) */
    public function all(string $key): array
    {
        $found = [];
        foreach ($this->attributes as [$name, $value]) {
            if ($name === $key) {
                $found[] = $value;
            }
        }

        return $found;
    }

    /** @return list<?int> each `Max-Age` in seconds, null when it is not an integer */
    public function maxAges(): array
    {
        return array_map(static function (?string $value): ?int {
            $value ??= '';
            $digits = str_starts_with($value, '-') ? substr($value, 1) : $value;
            if ($digits === '' || strspn($digits, '0123456789') !== strlen($digits)) {
                return null;
            }
            $negative = str_starts_with($value, '-');
            $trimmed = ltrim($digits, '0');
            $max = (string) PHP_INT_MAX;
            if (strlen($trimmed) > strlen($max) || (strlen($trimmed) === strlen($max) && strcmp($trimmed, $max) > 0)) {
                return $negative ? PHP_INT_MIN : PHP_INT_MAX;
            }

            return $negative ? -(int) $digits : (int) $digits;
        }, $this->all('max-age'));
    }

    /**
     * Each `Expires` as Unix seconds, null when it is not an RFC 2822 date in GMT. Stricter than
     * the reference's `Date.parse`: a dashed date, a wrong weekday, lower-case names, a one-digit
     * hour or a two-digit year is null, which can only fail a backend.
     *
     * @return list<?int>
     */
    public function expiries(): array
    {
        return array_map(
            static fn (?string $value): ?int => self::strictDate($value ?? ''),
            $this->all('expires'),
        );
    }

    /**
     * Each `Expires` ending ` GMT` that {@see expiries()} cannot read but a browser's lenient
     * parser can: dashes for spaces, any weekday or none. A twin comparison must not pass a
     * cleared cookie as set because of its date's format.
     *
     * @return list<int>
     */
    public function looseExpiries(): array
    {
        $found = [];
        foreach ($this->all('expires') as $value) {
            if ($value === null || ! str_ends_with($value, ' GMT') || self::strictDate($value) !== null) {
                continue;
            }
            $spaced = str_replace('-', ' ', $value);
            $comma = strpos($spaced, ',');
            $date = trim($comma === false ? $spaced : substr($spaced, $comma + 1));
            if (preg_match('/^(\d{1,2}) ('.self::MONTHS.') (\d{4}) (\d{1,2}):(\d{1,2}):(\d{1,2}) GMT$/D', $date, $m) !== 1) {
                continue;
            }
            $time = self::time((int) $m[3], $m[2], (int) $m[1], (int) $m[4], (int) $m[5], (int) $m[6]);
            if ($time !== null) {
                $found[] = $time;
            }
        }

        return $found;
    }

    /**
     * An unambiguous clear (D138): an empty value, a `Max-Age` of 0 or less, or a valid `Expires`
     * at or before `$now`.
     */
    public function clears(int $now): bool
    {
        if ($this->value === '') {
            return true;
        }
        foreach ($this->maxAges() as $age) {
            if ($age !== null && $age <= 0) {
                return true;
            }
        }
        foreach ($this->expiries() as $expires) {
            if ($expires !== null && $expires <= $now) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the attribute problems every strict cookie shares, prefixed `$at: ` */
    public function secureProblems(string $at): array
    {
        $problems = [];
        if ($this->all('secure') === []) {
            $problems[] = "{$at}: no Secure";
        }
        $sameSite = $this->all('samesite');
        $sameSiteOk = $sameSite !== [] && array_all(
            $sameSite,
            static fn (?string $value): bool => $value !== null
                && (strcasecmp($value, 'lax') === 0 || strcasecmp($value, 'strict') === 0),
        );
        if (! $sameSiteOk) {
            $problems[] = "{$at}: SameSite is not Lax or Strict";
        }
        $path = $this->all('path');
        if ($path === [] || ! array_all($path, static fn (?string $value): bool => $value === '/')) {
            $problems[] = "{$at}: Path is not /";
        }
        if ($this->all('domain') !== []) {
            $problems[] = "{$at}: has Domain";
        }

        return $problems;
    }

    /**
     * RFC 2822 `[day-name ","] day month year hour ":" minute [":" second] GMT`, with the weekday
     * checked against the date.
     */
    private static function strictDate(string $value): ?int
    {
        $pattern = '/^(?:('.self::DAYS.')\s*,\s*)?(\d{1,2})\s+('.self::MONTHS.')\s+(\d{4})\s+(\d{2}):(\d{2})(?::(\d{2}))?\s+GMT$/D';
        if (! str_ends_with($value, ' GMT') || preg_match($pattern, $value, $m, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }
        $time = self::time((int) $m[4], (string) $m[3], (int) $m[2], (int) $m[5], (int) $m[6], (int) ($m[7] ?? 0));
        if ($time === null) {
            return null;
        }
        if ($m[1] !== null && gmdate('D', $time) !== $m[1]) {
            return null;
        }

        return $time;
    }

    private static function time(int $year, string $month, int $day, int $hour, int $minute, int $second): ?int
    {
        $number = intdiv((int) strpos(self::MONTHS, $month), 4) + 1;
        if (! checkdate($number, $day, $year) || $hour > 23 || $minute > 59 || $second > 60) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat(
            '!Y-n-j G:i:s',
            sprintf('%04d-%d-%d %d:%02d:%02d', $year, $number, $day, $hour, $minute, min($second, 59)),
            new DateTimeZone('UTC'),
        );

        return $date === false ? null : $date->getTimestamp();
    }
}
