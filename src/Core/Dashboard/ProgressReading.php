<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Dashboard;

use Brick\Math\BigDecimal;
use InvalidArgumentException;
use JsonSerializable;
use Xite\Xitekit\Core\Chart\ChartData;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Lint\Lint;

/**
 * One reading of a progress bar (D119): `value` from 0 to `max` (above 0), an optional
 * server-localized `valueText` ("3 of 5 steps") and tone. It is also the answer of a lazy
 * progress widget's URL (`$defs/progressWidgetResponse`).
 */
final readonly class ProgressReading implements JsonSerializable
{
    public const int MAX_VALUE_TEXT = 64;

    private function __construct(
        public int|string $value,
        public int|string $max,
        public ?string $valueText = null,
        public ?Tone $tone = null,
    ) {}

    /** @throws InvalidArgumentException */
    public static function of(BigDecimal|int|string $value, BigDecimal|int|string $max): self
    {
        $value = ChartData::figureOf($value, 'progress value');
        $max = ChartData::figureOf($max, 'progress max');
        $decimal = BigDecimal::of($value);
        if ($decimal->isNegative()) {
            throw new InvalidArgumentException("progress value {$value} is negative");
        }
        if (! BigDecimal::of($max)->isPositive()) {
            throw new InvalidArgumentException("progress max {$max} is not above 0");
        }
        if ($decimal->isGreaterThan($max)) {
            throw new InvalidArgumentException("progress value {$value} is above its max {$max}");
        }

        return new self($value, $max);
    }

    public function valueText(string $text): self
    {
        return new self($this->value, $this->max, Check::text($text, self::MAX_VALUE_TEXT, 'a progress valueText'), $this->tone);
    }

    public function tone(Tone $tone): self
    {
        return new self($this->value, $this->max, $this->valueText, $tone);
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     */
    public function toWire(): array
    {
        return array_filter([
            'value' => $this->value,
            'max' => $this->max,
            'valueText' => $this->valueText,
            'tone' => $this->tone?->value,
        ], static fn (mixed $entry): bool => $entry !== null);
    }

    /**
     * The answer of a lazy progress widget.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidPayload
     */
    public function toArray(): array
    {
        $payload = $this->toWire();
        $problems = Lint::problems('dashboard#/$defs/progressWidgetResponse', CanonicalJson::decode(CanonicalJson::encode($payload)));
        if ($problems !== []) {
            throw new InvalidPayload($problems[0]);
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
