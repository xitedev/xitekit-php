<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Phone;

use Xite\Xitekit\Core\Phone;

/**
 * An account number in E.164 (`+` and 7 to 15 digits, no leading zero) with the region it was
 * entered for. Two numbers are equal when their E.164 forms are: one number is one account.
 * Never a non-geographic number (D114): an account needs a number with a region, so neither the
 * account store nor the code sender ever sees one.
 */
final readonly class PhoneNumber
{
    private function __construct(public string $e164, public string $country) {}

    /**
     * A submitted `phone` value (`{number, country}`): null unless `number` is E.164 (spaces,
     * dashes, dots and brackets dropped), `country` is one of `$countries` (compared without
     * case) and the calling code is not non-geographic. The check is syntactic only; an
     * application that needs the region's numbering plan checks more in
     * {@see PhoneAccounts::accepts()}.
     *
     * @param  list<string>  $countries
     */
    public static function parse(mixed $value, array $countries): ?self
    {
        $members = is_object($value) ? get_object_vars($value) : $value;
        if (! is_array($members) || ! is_string($members['number'] ?? null) || ! is_string($members['country'] ?? null)) {
            return null;
        }
        $country = strtoupper($members['country']);
        if (! in_array($country, array_map(strtoupper(...), $countries), true)) {
            return null;
        }
        $raw = trim($members['number']);
        if (! str_starts_with($raw, '+')) {
            return null;
        }
        $digits = str_replace([' ', '-', '.', '(', ')'], '', substr($raw, 1));
        if (preg_match('/^[1-9][0-9]{6,14}$/D', $digits) !== 1 || Phone::isNonGeographicNumber('+'.$digits)) {
            return null;
        }

        return new self('+'.$digits, $country);
    }

    /** A stored number: E.164 with an upper-case region, never non-geographic. */
    public static function stored(string $e164, string $country): ?self
    {
        if (preg_match('/^\+[1-9][0-9]{6,14}$/D', $e164) !== 1 || preg_match('/^[A-Z]{2}$/D', $country) !== 1 || Phone::isNonGeographicNumber($e164)) {
            return null;
        }

        return new self($e164, $country);
    }

    public function equals(self $other): bool
    {
        return $this->e164 === $other->e164;
    }

    /** The first `$length` characters: a prefix, never the number. */
    public function prefix(int $length): string
    {
        return substr($this->e164, 0, $length);
    }

    /** @return array<string, string> a number is personal data: only its prefix is shown */
    public function __debugInfo(): array
    {
        return ['e164' => $this->prefix(4).'…'];
    }
}
