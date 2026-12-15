<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Money;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use IntlException;
use InvalidArgumentException;
use JsonSerializable;
use NumberFormatter;
use ResourceBundle;
use stdClass;
use ValueError;

/**
 * A money value (§8.13): `{amount, currency}` with a decimal string amount at the ISO 4217
 * minor unit of the currency (`"12.50"` USD and HUF, `"1.500"` IQD, `"1200"` JPY), or at a
 * declared precision up to 8 digits. Arithmetic is exact decimal arithmetic, never a float.
 */
final readonly class Money implements JsonSerializable
{
    /** Most fraction digits an amount may carry. */
    public const int MAX_PRECISION = 8;

    /** Longest amount text read from a client. */
    private const int MAX_AMOUNT_LENGTH = 40;

    private function __construct(public BigDecimal $amount, public Currency $currency)
    {
        if (strlen($amount->toString()) > self::MAX_AMOUNT_LENGTH) {
            throw new InvalidMoney(MoneyError::InvalidAmount, sprintf('the amount has more than %d characters', self::MAX_AMOUNT_LENGTH));
        }
    }

    /**
     * `$amount` at the minor unit of `$currency`; padding and dropping zeros only.
     *
     * @throws InvalidMoney
     */
    public static function of(BigDecimal|int|string $amount, Currency|string $currency): self
    {
        $currency = self::currency($currency);

        return self::withPrecision($amount, $currency, $currency->minorUnit());
    }

    /**
     * `$amount` at `$precision` fraction digits (the minor unit up to `MAX_PRECISION`).
     *
     * @throws InvalidMoney
     */
    public static function withPrecision(BigDecimal|int|string $amount, Currency|string $currency, int $precision): self
    {
        $currency = self::currency($currency);
        if ($precision < $currency->minorUnit() || $precision > self::MAX_PRECISION) {
            throw new InvalidMoney(
                MoneyError::InvalidPrecision,
                sprintf('precision %d is outside %d..=%d for %s', $precision, $currency->minorUnit(), self::MAX_PRECISION, $currency->code),
            );
        }

        return new self(self::atScale(self::decimal($amount), $precision), $currency);
    }

    /**
     * `$amount` rounded half to even to the minor unit of `$currency`.
     *
     * @throws InvalidMoney
     */
    public static function round(BigDecimal|int|string $amount, Currency|string $currency): self
    {
        $currency = self::currency($currency);

        return new self(self::decimal($amount)->toScale($currency->minorUnit(), RoundingMode::HalfEven), $currency);
    }

    /**
     * Server-side input (`fixtures/money/canonicalize`): `-?[0-9]+(.[0-9]+)?` and a currency code,
     * at the minor unit or `$precision`. Leading zeros and trailing zeros go, extra significant
     * digits fail, negative zero becomes zero.
     *
     * @throws InvalidMoney
     */
    public static function canonicalize(string $amount, string $currency, ?int $precision = null): self
    {
        if (strlen($amount) > self::MAX_AMOUNT_LENGTH || preg_match('/^-?[0-9]+(\.[0-9]+)?$/D', $amount) !== 1) {
            throw self::invalidAmount($amount, 'is not a decimal amount');
        }
        $currency = Currency::of($currency);

        return self::withPrecision(BigDecimal::of($amount), $currency, $precision ?? $currency->minorUnit());
    }

    /**
     * A wire value: a plain decimal amount (no leading zeros, no negative zero, at most 40
     * characters) with at least the minor unit and at most `MAX_PRECISION` fraction digits.
     *
     * @throws InvalidMoney
     */
    public static function parse(string $amount, string $currency): self
    {
        $currency = Currency::of($currency);
        if (strlen($amount) > self::MAX_AMOUNT_LENGTH || preg_match('/^-?(0|[1-9][0-9]*)(\.[0-9]+)?$/D', $amount) !== 1) {
            throw self::invalidAmount($amount, 'is not a plain decimal amount');
        }
        $value = BigDecimal::of($amount);
        if ($value->isZero() && str_starts_with($amount, '-')) {
            throw self::invalidAmount($amount, 'is negative zero');
        }
        if ($value->getScale() > self::MAX_PRECISION) {
            throw new InvalidMoney(MoneyError::ScaleExceedsPrecision, sprintf('`%s` has more than %d fraction digits', $amount, self::MAX_PRECISION));
        }
        if ($value->getScale() < $currency->minorUnit()) {
            throw self::invalidAmount($amount, sprintf('is not at the canonical scale of %s (%d digits)', $currency->code, $currency->minorUnit()));
        }

        return new self($value, $currency);
    }

    /**
     * A decoded wire object `{amount, currency}`, both strings, nothing else.
     *
     * @throws InvalidMoney
     */
    public static function fromWire(mixed $wire): self
    {
        $members = $wire instanceof stdClass ? get_object_vars($wire) : $wire;
        if (! is_array($members) || array_keys($members) !== ['amount', 'currency'] && array_keys($members) !== ['currency', 'amount']) {
            throw new InvalidMoney(MoneyError::InvalidAmount, 'a money value is exactly {amount, currency}');
        }
        if (! is_string($members['amount'])) {
            throw new InvalidMoney(MoneyError::InvalidAmount, 'a money amount is a decimal string');
        }
        if (! is_string($members['currency'])) {
            throw new InvalidMoney(MoneyError::InvalidCurrency, 'a money currency is a code string');
        }

        return self::parse($members['amount'], $members['currency']);
    }

    /**
     * This amount times `$rate` (a plain decimal string), in `$to`, rounded half to even once.
     *
     * @throws InvalidMoney
     */
    public function convert(string $rate, Currency|string $to): self
    {
        if (strlen($rate) > self::MAX_AMOUNT_LENGTH || preg_match('/^(0|[1-9][0-9]*)(\.[0-9]+)?$/D', $rate) !== 1) {
            throw self::invalidAmount($rate, 'is not a plain non-negative decimal rate');
        }

        return self::round($this->amount->multipliedBy($rate), $to);
    }

    /**
     * This amount divided by `$by`, rounded half to even once to the minor unit.
     *
     * @throws InvalidArgumentException when `$by` is zero
     */
    public function dividedBy(int $by): self
    {
        if ($by === 0) {
            throw new InvalidArgumentException('money cannot be divided by zero');
        }

        return new self(
            $this->amount->dividedBy($by, $this->currency->minorUnit(), RoundingMode::HalfEven),
            $this->currency,
        );
    }

    /**
     * Display text (never parsed back): the locale's currency format, rounded half up (away from
     * zero) to the CLDR display digits of the currency or to `$scale`. A negative amount that
     * rounds to zero keeps its sign, as `Intl.NumberFormat` writes it.
     *
     * @throws InvalidArgumentException for a negative scale or a locale ICU refuses
     */
    public function format(string $locale, ?int $scale = null): string
    {
        if ($scale !== null && ($scale < 0 || $scale > self::MAX_PRECISION)) {
            throw new InvalidArgumentException("display scale {$scale} is outside 0..=".self::MAX_PRECISION);
        }
        try {
            $formatter = new NumberFormatter($locale, NumberFormatter::CURRENCY);
        } catch (IntlException|ValueError $e) {
            throw new InvalidArgumentException("locale `{$locale}` is not usable", 0, $e);
        }
        $formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $this->currency->code);
        $formatter->setAttribute(NumberFormatter::ROUNDING_MODE, NumberFormatter::ROUND_HALFUP);
        if ($scale !== null) {
            $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $scale);
            $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $scale);
        }
        // NumberFormatter takes floats only. A float with the same number of integer digits and
        // the same sign fixes separators, affixes and display digits; the exact digits of the
        // amount, rounded half up, are then written into that layout.
        $code = $this->currency->code;
        $layout = static fn (int $digits, bool $negative): string|false => $formatter->formatCurrency(
            ($negative ? -1 : 1) * 10.0 ** ($digits - 1),
            $code,
        );
        $count = static fn (string $text): int => (int) preg_match_all('/\p{Nd}/u', $text);
        $one = $layout(1, false);
        if ($one === false || $count($one) < 1) {
            return $this->amount->toString().' '.$this->currency->code;
        }
        $rounded = $this->amount->toScale($count($one) - 1, RoundingMode::HalfUp);
        $digits = str_replace(['-', '.'], '', $rounded->toString());
        $intDigits = strlen($rounded->abs()->toScale(0, RoundingMode::Down)->toString());
        $text = $layout($intDigits, $this->amount->isNegative());
        if ($text === false || $count($text) !== strlen($digits)) {
            return $rounded->toString().' '.$this->currency->code;
        }
        $text = self::withMinimumGrouping($text, $locale, $intDigits, $formatter);
        $zero = mb_ord($formatter->getSymbol(NumberFormatter::ZERO_DIGIT_SYMBOL) ?: '0', 'UTF-8');
        $next = 0;

        return (string) preg_replace_callback(
            '/\p{Nd}/u',
            static function () use (&$next, $digits, $zero): string {
                return (string) mb_chr($zero + (int) $digits[$next++], 'UTF-8');
            },
            $text,
        );
    }

    /**
     * CLDR `minimumGroupingDigits` (2 in `ka`: `1234,50 ₾` but `12 345,50 ₾`), which the legacy
     * NumberFormatter API ignores: with fewer integer digits than the grouping size plus that
     * minimum, the grouping separator is left out, as `Intl.NumberFormat` writes it.
     */
    private static function withMinimumGrouping(string $text, string $locale, int $intDigits, NumberFormatter $formatter): string
    {
        $bundle = ResourceBundle::create($locale, null);
        $elements = $bundle instanceof ResourceBundle ? $bundle->get('NumberElements') : null;
        $minimum = $elements instanceof ResourceBundle ? $elements->get('minimumGroupingDigits') : null;
        $minimum = is_string($minimum) || is_int($minimum) ? (int) $minimum : 1;
        $size = $formatter->getAttribute(NumberFormatter::GROUPING_SIZE);
        $size = is_int($size) && $size > 0 ? $size : 3;
        if ($minimum <= 1 || $intDigits >= $size + $minimum) {
            return $text;
        }
        $separator = $formatter->getSymbol(NumberFormatter::MONETARY_GROUPING_SEPARATOR_SYMBOL);
        if ($separator === false || $separator === '') {
            return $text;
        }

        return (string) preg_replace('/(?<=\p{Nd})'.preg_quote($separator, '/').'(?=\p{Nd})/u', '', $text);
    }

    /** The amount text: `"12.50"`. */
    public function amountString(): string
    {
        return $this->amount->toString();
    }

    /** @return array{amount: string, currency: string} */
    public function jsonSerialize(): array
    {
        return ['amount' => $this->amountString(), 'currency' => $this->currency->code];
    }

    private static function currency(Currency|string $currency): Currency
    {
        return $currency instanceof Currency ? $currency : Currency::of($currency);
    }

    private static function decimal(BigDecimal|int|string $amount): BigDecimal
    {
        if ($amount instanceof BigDecimal || is_int($amount)) {
            return BigDecimal::of($amount);
        }
        if (strlen($amount) > self::MAX_AMOUNT_LENGTH || preg_match('/^-?[0-9]+(\.[0-9]+)?$/D', $amount) !== 1) {
            throw self::invalidAmount($amount, 'is not a decimal amount');
        }

        return BigDecimal::of($amount);
    }

    private static function atScale(BigDecimal $amount, int $scale): BigDecimal
    {
        if ($amount->getScale() > $scale) {
            $stripped = $amount->strippedOfTrailingZeros();
            if ($stripped->getScale() > $scale) {
                throw new InvalidMoney(MoneyError::ScaleExceedsPrecision, sprintf('`%s` has more than %d fraction digits', $amount, $scale));
            }
            $amount = $stripped;
        }

        return $amount->toScale($scale);
    }

    private static function invalidAmount(string $amount, string $why): InvalidMoney
    {
        return new InvalidMoney(MoneyError::InvalidAmount, '`'.addcslashes($amount, "\0..\37\\").'` '.$why);
    }
}
