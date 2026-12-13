<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

use InvalidArgumentException;
use JsonSerializable;
use stdClass;

/**
 * A column or field mask (`mask.schema.json`): the server sends masked text, never the value.
 * `phone` keeps up to 8 trailing digits of an E.164 number, `full` keeps nothing, `partial`
 * keeps 1 to 4 trailing ASCII letters or digits of a long enough text.
 */
final readonly class Mask implements JsonSerializable
{
    public const string PHONE_MASK = '•••• ••';

    public const string FULL_MASK = '••••••••';

    public const string PARTIAL_PREFIX = '•••• ';

    public function __construct(public MaskKind $kind, public ?int $keep = null) {}

    public static function phone(int $keep): self
    {
        return new self(MaskKind::Phone, $keep);
    }

    public static function full(): self
    {
        return new self(MaskKind::Full);
    }

    public static function partial(int $keep): self
    {
        return new self(MaskKind::Partial, $keep);
    }

    /**
     * The mask a wire object describes.
     *
     * @throws InvalidArgumentException for unknown members, a wrong type or a broken rule
     */
    public static function fromWire(mixed $wire): self
    {
        $members = $wire instanceof stdClass ? get_object_vars($wire) : $wire;
        if (! is_array($members) || array_is_list($members) && $members !== []) {
            throw new InvalidArgumentException('a mask is an object');
        }
        $unknown = array_diff(array_map(strval(...), array_keys($members)), ['kind', 'keep']);
        if ($unknown !== []) {
            throw new InvalidArgumentException('unknown mask member `'.reset($unknown).'`');
        }
        $kind = is_string($members['kind'] ?? null) ? MaskKind::tryFrom($members['kind']) : null;
        if ($kind === null) {
            throw new InvalidArgumentException('mask `kind` is phone, full or partial');
        }
        $keep = $members['keep'] ?? null;
        if (array_key_exists('keep', $members) && (! is_int($keep) || $keep < 0 || $keep > 255)) {
            throw new InvalidArgumentException('mask `keep` is a small non-negative integer');
        }
        if ($keep !== null && ! is_int($keep)) {
            throw new InvalidArgumentException('mask `keep` is an integer');
        }
        $mask = new self($kind, $keep);
        $problem = $mask->problem();
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }

        return $mask;
    }

    /** Why this mask breaks `mask.schema.json`, if it does. */
    public function problem(): ?string
    {
        return match (true) {
            $this->keep !== null && ($this->keep < 0 || $this->keep > 255) => "mask `keep` {$this->keep} is outside 0..=255",
            $this->kind === MaskKind::Phone && $this->keep !== null && $this->keep > 8 => "phone mask `keep` {$this->keep} is above 8",
            $this->kind === MaskKind::Full && $this->keep !== null => 'a full mask has no `keep`',
            $this->kind === MaskKind::Partial && $this->keep === null => 'a partial mask needs `keep`',
            $this->kind === MaskKind::Partial && ($this->keep < 1 || $this->keep > 4) => "partial mask `keep` {$this->keep} is outside 1..=4",
            default => null,
        };
    }

    /**
     * The masked text for `$value` (a decoded JSON value); null for null. A mask that breaks
     * its rule keeps nothing.
     */
    public function apply(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($this->problem() !== null) {
            return $this->kind === MaskKind::Phone ? self::PHONE_MASK : self::FULL_MASK;
        }
        $keep = $this->keep ?? 0;

        return match ($this->kind) {
            MaskKind::Phone => self::maskPhone($value, $keep),
            MaskKind::Full => self::FULL_MASK,
            MaskKind::Partial => is_string($value) ? self::maskPartial(Text::trim($value), $keep) : self::FULL_MASK,
        };
    }

    /** Whether `$masked` is a text this mask can produce. */
    public function fits(string $masked): bool
    {
        if ($this->problem() !== null) {
            return false;
        }
        $keep = $this->keep ?? 0;
        $tail = static function (string $prefix, string $class) use ($masked, $keep): bool {
            if ($keep === 0 || ! str_starts_with($masked, $prefix)) {
                return false;
            }
            $rest = substr($masked, strlen($prefix));

            return strlen($rest) === $keep && preg_match('/^['.$class.']+$/D', $rest) === 1;
        };

        return match ($this->kind) {
            MaskKind::Phone => $masked === self::PHONE_MASK || $tail(self::PHONE_MASK.' ', '0-9'),
            MaskKind::Full => $masked === self::FULL_MASK,
            MaskKind::Partial => $masked === self::FULL_MASK || $tail(self::PARTIAL_PREFIX, 'A-Za-z0-9'),
        };
    }

    /**
     * @return array{kind: string, keep?: int}
     *
     * @throws InvalidArgumentException when the mask breaks its rule
     */
    public function jsonSerialize(): array
    {
        $problem = $this->problem();
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }

        return $this->keep === null
            ? ['kind' => $this->kind->value]
            : ['kind' => $this->kind->value, 'keep' => $this->keep];
    }

    private static function maskPhone(mixed $value, int $keep): string
    {
        $number = match (true) {
            $value instanceof stdClass => $value->number ?? null,
            is_array($value) && ! array_is_list($value) => $value['number'] ?? null,
            default => $value,
        };
        if (is_string($number) && $keep > 0 && self::isE164($number) && strlen($number) > $keep + 7) {
            return self::PHONE_MASK.' '.substr($number, -$keep);
        }

        return self::PHONE_MASK;
    }

    private static function maskPartial(string $text, int $keep): string
    {
        if (! Text::isUtf8($text)) {
            return self::FULL_MASK;
        }
        $points = mb_str_split($text, 1, 'UTF-8');
        if (count($points) < 2 * $keep + 4) {
            return self::FULL_MASK;
        }
        $tail = implode('', array_slice($points, -$keep));

        return preg_match('/^[A-Za-z0-9]+$/D', $tail) === 1 ? self::PARTIAL_PREFIX.$tail : self::FULL_MASK;
    }

    private static function isE164(string $number): bool
    {
        return preg_match('/^\+[1-9][0-9]{6,14}$/D', $number) === 1;
    }
}
