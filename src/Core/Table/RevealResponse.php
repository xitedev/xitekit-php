<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;
use Xite\Xitekit\Core\Money\Money;
use Xite\Xitekit\Core\Number;
use Xite\Xitekit\Core\Phone;

/**
 * The answer of a reveal (`reveal.schema.json`): `{value}`, the raw value of one masked cell:
 * `null`, a boolean, a safe integer, text (fractions as decimal strings, D19), money or a phone.
 * Never serialized on its own: the Laravel `Reveal::answer` writes it after the audit entry.
 */
final readonly class RevealResponse
{
    private function __construct(#[\SensitiveParameter] public Money|Phone|string|int|bool|null $value) {}

    /** @throws InvalidArgumentException for an unsafe integer, text that is not UTF-8 or an invalid phone */
    public static function of(#[\SensitiveParameter] Money|Phone|string|int|bool|null $value): self
    {
        if (is_int($value) && ! Number::isSafe($value)) {
            throw new InvalidArgumentException('reveal: a number is a safe integer');
        }
        if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('reveal: text is UTF-8');
        }
        if ($value instanceof Phone && $value->problem() !== null) {
            throw new InvalidArgumentException('reveal: '.$value->problem());
        }

        return new self($value);
    }

    /** @return array{value: mixed} */
    public function toArray(): array
    {
        return ['value' => $this->value instanceof Money || $this->value instanceof Phone ? $this->value->jsonSerialize() : $this->value];
    }
}
