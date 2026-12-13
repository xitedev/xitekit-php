<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Dashboard;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use InvalidArgumentException;
use Xite\Xitekit\Core\Chart\ChartData;
use Xite\Xitekit\Core\Money\Currency;
use Xite\Xitekit\Core\Money\InvalidMoney;
use Xite\Xitekit\Core\Money\Money;
use Xite\Xitekit\Core\Text;

/**
 * Change of a number stat against a comparison period (`$defs/delta`): a magnitude that is
 * never negative, a direction and an optional tone, unit and period label (D64). Without
 * `percent()` the magnitude is in the stat's unit; on a money stat it goes out as an amount at
 * the currency scale.
 */
final readonly class StatDelta
{
    public const int MAX_LABEL = 60;

    private function __construct(
        public BigDecimal $value,
        public Direction $direction,
        public ?Tone $tone = null,
        public bool $percent = false,
        public ?string $label = null,
    ) {}

    /**
     * A change of magnitude `$value` in `$direction`; `up` and `down` need a non-zero magnitude.
     *
     * @throws InvalidArgumentException
     */
    public static function of(BigDecimal|int|string $value, Direction $direction): self
    {
        $value = self::decimal($value);
        if ($value->isNegative()) {
            throw new InvalidArgumentException("delta value {$value} is negative; the sign goes in the direction");
        }
        if ($value->isZero() && $direction !== Direction::Flat) {
            throw new InvalidArgumentException("a `{$direction->value}` delta needs a non-zero magnitude");
        }

        return new self($value, $direction);
    }

    public static function up(BigDecimal|int|string $value): self
    {
        return self::of($value, Direction::Up);
    }

    public static function down(BigDecimal|int|string $value): self
    {
        return self::of($value, Direction::Down);
    }

    public static function flat(BigDecimal|int|string $value = 0): self
    {
        return self::of($value, Direction::Flat);
    }

    /** The direction from the sign of `$change`: positive up, negative down, zero flat. */
    public static function change(BigDecimal|int|string $change): self
    {
        $change = self::decimal($change);

        return self::of($change->abs(), match (true) {
            $change->isZero() => Direction::Flat,
            $change->isPositive() => Direction::Up,
            default => Direction::Down,
        });
    }

    /** Whether the change is good or bad, independent of its direction. */
    public function tone(Tone $tone): self
    {
        return new self($this->value, $this->direction, $tone, $this->percent, $this->label);
    }

    /** The magnitude is a percentage (`12.5` is 12.5 %). */
    public function percent(): self
    {
        return new self($this->value, $this->direction, $this->tone, true, $this->label);
    }

    /**
     * The comparison period ("vs last month"): one line of 1 to 60 characters, not blank, no
     * figures (D64).
     *
     * @throws InvalidArgumentException
     */
    public function label(string $label): self
    {
        $blank = preg_match('/^[\t\n\v\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]*$/u', $label) === 1;
        $breaks = preg_match('/[\x{0}-\x{1F}\x{7F}-\x{9F}\x{2028}\x{2029}]/u', $label) === 1;
        if (! Text::isUtf8($label) || $blank || $breaks || Text::length($label) > self::MAX_LABEL) {
            throw new InvalidArgumentException('a delta label is one line of 1 to '.self::MAX_LABEL.' characters, not blank');
        }

        return new self($this->value, $this->direction, $this->tone, $this->percent, $label);
    }

    /**
     * The wire form for a stat in `$currency` (null for a number stat).
     *
     * @internal
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException when the magnitude has no encoding
     */
    public function toWire(?Currency $currency): array
    {
        if ($currency !== null && ! $this->percent) {
            try {
                $value = Money::of($this->value, $currency)->amountString();
            } catch (InvalidMoney $error) {
                throw new InvalidArgumentException("money delta: {$error->getMessage()}", 0, $error);
            }
        } else {
            $value = ChartData::figureOf($this->value, 'delta');
        }

        return array_filter([
            'value' => $value,
            'direction' => $this->direction->value,
            'tone' => $this->tone?->value,
            'unit' => $this->percent ? 'percent' : null,
            'label' => $this->label,
        ], static fn (mixed $entry): bool => $entry !== null);
    }

    private static function decimal(BigDecimal|int|string $value): BigDecimal
    {
        try {
            return BigDecimal::of($value);
        } catch (MathException $error) {
            throw new InvalidArgumentException("delta value `{$value}` is no decimal number", 0, $error);
        }
    }
}
