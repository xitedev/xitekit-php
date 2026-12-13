<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

use InvalidArgumentException;
use JsonSerializable;
use stdClass;

/**
 * A phone wire value (`phone.schema.json`): `{number, country}` with an E.164 number and the
 * region it belongs to; a number with a non-geographic calling code has `country: null` (D114).
 * Parsing text and display strings come with the phone accounts (PHP-12).
 */
final readonly class Phone implements JsonSerializable
{
    /** Non-geographic calling codes (ITU-T E.164 global services). */
    public const array NON_GEOGRAPHIC_CALLING_CODES = ['800', '808', '870', '878', '881', '882', '883', '888', '979'];

    public function __construct(public string $number, public ?string $country) {}

    public static function nonGeographic(string $number): self
    {
        return new self($number, null);
    }

    /**
     * A decoded wire object: exactly `number` and `country` (present, maybe null).
     *
     * @throws InvalidArgumentException
     */
    public static function fromWire(mixed $wire): self
    {
        $members = $wire instanceof stdClass ? get_object_vars($wire) : $wire;
        if (! is_array($members) || ! array_key_exists('number', $members) || ! array_key_exists('country', $members) || count($members) !== 2) {
            throw new InvalidArgumentException('a phone value is exactly {number, country}');
        }
        [$number, $country] = [$members['number'], $members['country']];
        if (! is_string($number) || ($country !== null && ! is_string($country))) {
            throw new InvalidArgumentException('a phone value is {number: string, country: string|null}');
        }
        $phone = new self($number, $country);
        $problem = $phone->problem();
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }

        return $phone;
    }

    /** Whether `$number` starts with a non-geographic calling code. */
    public static function isNonGeographicNumber(string $number): bool
    {
        if (! str_starts_with($number, '+')) {
            return false;
        }
        foreach (self::NON_GEOGRAPHIC_CALLING_CODES as $code) {
            if (str_starts_with($number, '+'.$code)) {
                return true;
            }
        }

        return false;
    }

    /** Why this value breaks `phone.schema.json` or D114, if it does. */
    public function problem(): ?string
    {
        $shape = $this->country === null
            ? preg_match('/^\+[0-9]{10,15}$/D', $this->number) === 1
            : preg_match('/^\+[1-9][0-9]{6,14}$/D', $this->number) === 1
                && preg_match('/^[A-Z]{2}$/D', $this->country) === 1;
        if (! $shape) {
            return 'a phone value is `{number: E.164, country}` (phone.schema.json)';
        }

        return match (true) {
            $this->country === null && ! self::isNonGeographicNumber($this->number) => 'a phone value without a region needs a non-geographic calling code (D114)',
            $this->country !== null && self::isNonGeographicNumber($this->number) => 'a non-geographic phone number has no region: send `country: null` (D114)',
            default => null,
        };
    }

    /**
     * @return array{number: string, country: string|null}
     *
     * @throws InvalidArgumentException when the value breaks its rule
     */
    public function jsonSerialize(): array
    {
        $problem = $this->problem();
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }

        return ['number' => $this->number, 'country' => $this->country];
    }
}
