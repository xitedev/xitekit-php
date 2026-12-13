<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Dashboard;

use Brick\Math\BigDecimal;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use JsonSerializable;
use Xite\Xitekit\Core\Badge;
use Xite\Xitekit\Core\Chart\ChartData;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Lint\Lint;
use Xite\Xitekit\Core\Money\Money;
use Xite\Xitekit\Core\Text;
use Xite\Xitekit\Core\Validate;

/**
 * What a stat shows (D55): a number or money with an optional change, or a typed value that may
 * be `null` ("no value yet"). It is also the answer of a lazy stat's URL
 * (`$defs/statWidgetResponse`, D56): `{valueType?, value, delta?}`. Send that answer with
 * `Cache-Control: no-store` when the stat refreshes (D167).
 */
final readonly class StatContent implements JsonSerializable
{
    public const int MAX_TEXT = 120;

    private function __construct(
        public ?StatValueType $type,
        private int|string|Money|Badge|StatLink|null $value,
        public ?StatDelta $delta = null,
    ) {}

    /**
     * A number (a safe integer or a decimal, sent as a canonical decimal string) or money at the
     * canonical scale of its currency (a stat has no precision).
     *
     * @throws InvalidArgumentException
     */
    public static function number(Money|BigDecimal|int|string $value): self
    {
        if ($value instanceof Money) {
            if ($value->amount->getScale() !== $value->currency->minorUnit()) {
                throw new InvalidArgumentException("money `{$value->amountString()}` {$value->currency->code} is not at the canonical scale ({$value->currency->minorUnit()} digits); a stat has no precision");
            }

            return new self(null, $value);
        }

        return new self(null, ChartData::figureOf($value, 'stat value'));
    }

    /** @throws InvalidArgumentException */
    public static function text(?string $text): self
    {
        if ($text !== null && (! Text::isUtf8($text) || Text::length($text) < 1 || Text::length($text) > self::MAX_TEXT)) {
            throw new InvalidArgumentException('a text stat has 1 to '.self::MAX_TEXT.' characters');
        }

        return new self(StatValueType::Text, $text);
    }

    /**
     * A calendar date `YYYY-MM-DD`; a date-time gives its own calendar date.
     *
     * @throws InvalidArgumentException
     */
    public static function date(string|DateTimeInterface|null $date): self
    {
        if ($date instanceof DateTimeInterface) {
            $date = $date->format('Y-m-d');
        }
        if ($date !== null && ! Validate::date($date)) {
            throw new InvalidArgumentException("date stat `{$date}` is not a date `YYYY-MM-DD`");
        }

        return new self(StatValueType::Date, $date);
    }

    /**
     * An instant, sent in UTC as `YYYY-MM-DDTHH:MM:SSZ`.
     *
     * @throws InvalidArgumentException
     */
    public static function datetime(string|DateTimeInterface|null $instant): self
    {
        if ($instant instanceof DateTimeInterface) {
            $instant = \DateTimeImmutable::createFromInterface($instant)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        }
        if ($instant !== null && ! Validate::instant($instant)) {
            throw new InvalidArgumentException("datetime stat `{$instant}` is not a UTC instant `YYYY-MM-DDTHH:MM:SSZ`");
        }

        return new self(StatValueType::Datetime, $instant);
    }

    public static function badge(?Badge $badge): self
    {
        return new self(StatValueType::Badge, $badge);
    }

    public static function link(?StatLink $link): self
    {
        return new self(StatValueType::Link, $link);
    }

    /** No value yet, of `$type`. */
    public static function none(StatValueType $type): self
    {
        return new self($type, null);
    }

    /**
     * The same number with a change; only a number or money has one.
     *
     * @throws InvalidArgumentException
     */
    public function delta(StatDelta $delta): self
    {
        if ($this->type !== null) {
            throw new InvalidArgumentException("a {$this->type->value} stat has no delta; only a number has one");
        }

        return new self(null, $this->value, $delta);
    }

    /**
     * `{valueType?, value, delta?}`.
     *
     * @internal
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException when the delta has no encoding at the stat's currency
     */
    public function toWire(): array
    {
        $value = $this->value;
        $wire = $this->type === null ? [] : ['valueType' => $this->type->value];
        $wire['value'] = match (true) {
            $value instanceof Money => $value->jsonSerialize(),
            $value instanceof Badge, $value instanceof StatLink => $value->toArray(),
            default => $value,
        };
        if ($this->delta !== null) {
            $wire['delta'] = $this->delta->toWire($value instanceof Money ? $value->currency : null);
        }

        return $wire;
    }

    /**
     * The answer of a lazy stat.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidPayload
     */
    public function toArray(): array
    {
        try {
            $payload = $this->toWire();
        } catch (InvalidArgumentException $error) {
            throw new InvalidPayload("lazy stat: {$error->getMessage()}", 0, $error);
        }
        $problems = Lint::problems('dashboard#/$defs/statWidgetResponse', CanonicalJson::decode(CanonicalJson::encode($payload)));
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
