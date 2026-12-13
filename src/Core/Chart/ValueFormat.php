<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Chart;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Money\Currency;

/** How the renderer formats chart values (`valueFormat`): a style, never code. */
final readonly class ValueFormat
{
    private function __construct(public FormatStyle $style, public ?Currency $currency, public ?int $decimals) {}

    public static function number(): self
    {
        return new self(FormatStyle::Number, null, null);
    }

    /** The values are already percentages (`12.5` shows as 12.5 %). */
    public static function percent(): self
    {
        return new self(FormatStyle::Percent, null, null);
    }

    /** Amounts in currency units (`"1250.5"`), not at the currency scale. */
    public static function money(Currency|string $currency): self
    {
        return new self(FormatStyle::Money, $currency instanceof Currency ? $currency : Currency::of($currency), null);
    }

    /**
     * Fraction digits, 0 to 6, for `number` and `percent`.
     *
     * @throws InvalidArgumentException
     */
    public function decimals(int $decimals): self
    {
        if ($this->style === FormatStyle::Money) {
            throw new InvalidArgumentException('a money valueFormat takes the currency digits');
        }

        return new self($this->style, null, Check::between($decimals, 0, 6, 'valueFormat decimals'));
    }

    /** @return array<string, string|int> */
    public function toArray(): array
    {
        return array_filter([
            'style' => $this->style->value,
            'currency' => $this->currency?->code,
            'decimals' => $this->decimals,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
