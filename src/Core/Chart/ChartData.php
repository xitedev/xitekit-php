<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Chart;

use Brick\Math\BigDecimal;
use DateTimeInterface;
use InvalidArgumentException;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Number;
use Xite\Xitekit\Core\Text;
use Xite\Xitekit\Core\UnsafeNumber;
use Xite\Xitekit\Core\Validate;

/**
 * The data of a chart (`$defs/chartData`, D78): labels with series of values, one part-of-whole
 * series, scatter points, a gauge reading or a waterfall (D228). Immutable: each builder call
 * returns a new value. It takes aggregates the
 * application has already scoped and authorized and lays them out; every figure is a safe
 * integer or a canonical decimal string (D68). Builders throw `InvalidArgumentException` at once.
 */
final class ChartData
{
    public const int MAX_LABELS = 1000;

    public const int MAX_SERIES = 20;

    public const int MAX_POINTS = 1000;

    public const int MAX_PART_LABELS = 50;

    public const int MAX_WATERFALL_LABELS = 100;

    private const int MAX_LABEL = 200;

    /** @var list<string>|null */
    private ?array $labels = null;

    /** @var list<array{key: string, label: string, color?: string, values?: list<int|string|null>, points?: list<array{x: int|string, y: int|string}>}> */
    private array $series = [];

    /** @var array{value: int|string, min: int|string, max: int|string}|null */
    private ?array $gauge = null;

    private ?TimeAxis $axis = null;

    /** @var list<int>|null */
    private ?array $totals = null;

    private function __construct() {}

    /** No data yet (a chart with nothing to show). */
    public static function none(): self
    {
        return new self;
    }

    /**
     * Category labels in the order given.
     *
     * @param  iterable<string>  $labels
     */
    public static function categories(iterable $labels): self
    {
        $data = new self;
        $data->labels = [];
        foreach ($labels as $label) {
            $data->labels[] = self::label($label);
        }
        if (count($data->labels) > self::MAX_LABELS) {
            throw new InvalidArgumentException(count($data->labels).' labels, at most '.self::MAX_LABELS);
        }
        if (count(array_unique($data->labels)) !== count($data->labels)) {
            throw new InvalidArgumentException('chart labels are unique');
        }

        return $data;
    }

    /** The labels of a time axis; place figures with {@see seriesAt()}. */
    public static function over(TimeAxis $axis): self
    {
        $data = self::categories($axis->labels);
        $data->axis = $axis;

        return $data;
    }

    /**
     * One part-of-whole series (`pie`, `donut`, `funnel`): label => value.
     *
     * @param  iterable<string, BigDecimal|int|string|null>  $parts
     */
    public static function parts(string $key, string $label, iterable $parts): self
    {
        $labels = [];
        $values = [];
        foreach ($parts as $part => $value) {
            $labels[] = (string) $part;
            $values[] = $value;
        }

        return self::categories($labels)->values($key, $label, $values);
    }

    /**
     * A waterfall (D228): changes and running totals in order.
     *
     * @param  iterable<WaterfallStep>  $steps
     */
    public static function waterfall(string $key, string $label, iterable $steps): self
    {
        $labels = [];
        $values = [];
        $totals = [];
        $sum = BigDecimal::zero();
        foreach ($steps as $step) {
            if ($step->change === null) {
                $totals[] = count($labels);
                $values[] = $sum;
            } else {
                $values[] = $step->change;
                $sum = $sum->plus($step->change);
            }
            $labels[] = $step->label;
        }
        $data = self::categories($labels)->values($key, $label, array_map(static fn (BigDecimal $value): int|string => self::figureOf($value, "series `{$key}`"), $values));
        $data->totals = $totals === [] ? null : $totals;

        return $data;
    }

    /** Scatter: add series with {@see points()}. */
    public static function scatter(): self
    {
        return new self;
    }

    /** One value between `min` (exclusive of `max`) and `max`. */
    public static function gauge(BigDecimal|int|string $value, BigDecimal|int|string $min, BigDecimal|int|string $max): self
    {
        $data = new self;
        $data->gauge = ['value' => self::figureOf($value, 'gauge'), 'min' => self::figureOf($min, 'gauge'), 'max' => self::figureOf($max, 'gauge')];
        if (self::compare($data->gauge['min'], $data->gauge['max']) >= 0) {
            throw new InvalidArgumentException('gauge min is not below max');
        }
        if (self::compare($data->gauge['value'], $data->gauge['min']) < 0 || self::compare($data->gauge['value'], $data->gauge['max']) > 0) {
            throw new InvalidArgumentException('gauge value is outside min and max');
        }

        return $data;
    }

    /**
     * A series of one figure per label, null for a gap.
     *
     * @param  iterable<BigDecimal|int|string|null>  $values
     */
    public function values(string $key, string $label, iterable $values): self
    {
        $figures = [];
        foreach ($values as $value) {
            $figures[] = $value === null ? null : self::figureOf($value, "series `{$key}`");
        }
        if ($this->labels === null && $figures !== []) {
            throw new InvalidArgumentException("series `{$key}` has values but the chart has no labels");
        }
        if ($this->labels !== null && count($figures) !== count($this->labels)) {
            throw new InvalidArgumentException("series `{$key}` has ".count($figures).' values for '.count($this->labels).' labels');
        }

        return (clone $this)->push(['key' => $key, 'label' => $label, 'values' => $figures]);
    }

    /**
     * A series by label: each figure at its label, missing labels as gaps.
     *
     * @param  iterable<string, BigDecimal|int|string|null>  $values
     */
    public function seriesByLabel(string $key, string $label, iterable $values): self
    {
        $pairs = [];
        foreach ($values as $at => $value) {
            $pairs[] = [(string) $at, $value];
        }

        return $this->placed($key, $label, $pairs);
    }

    /**
     * A series on the time axis: each figure into the bucket its date or instant falls in.
     *
     * @param  iterable<array{string|DateTimeInterface, BigDecimal|int|string|null}>  $values  `[at, value]` pairs
     */
    public function seriesAt(string $key, string $label, iterable $values): self
    {
        if ($this->axis === null) {
            throw new InvalidArgumentException("series `{$key}`: seriesAt needs a time axis (ChartData::over)");
        }
        $pairs = [];
        foreach ($values as [$at, $value]) {
            $pairs[] = [$this->axis->bucketOf($at), $value];
        }

        return $this->placed($key, $label, $pairs);
    }

    /**
     * A scatter series of `[x, y]` points.
     *
     * @param  iterable<array{BigDecimal|int|string, BigDecimal|int|string}>  $points
     */
    public function points(string $key, string $label, iterable $points): self
    {
        if ($this->labels !== null) {
            throw new InvalidArgumentException('a scatter chart has no labels');
        }
        $out = [];
        foreach ($points as [$x, $y]) {
            $out[] = ['x' => self::figureOf($x, "series `{$key}`"), 'y' => self::figureOf($y, "series `{$key}`")];
        }

        return (clone $this)->push(['key' => $key, 'label' => $label, 'points' => $out]);
    }

    /** A color token for the series `$key`. */
    public function color(string $key, string $color): self
    {
        foreach ($this->series as $index => $series) {
            if ($series['key'] === $key) {
                $copy = clone $this;
                $copy->series[$index]['color'] = Check::color($color);

                return $copy;
            }
        }

        throw new InvalidArgumentException("color for unknown series `{$key}`");
    }

    /** @return list<string>|null */
    public function labels(): ?array
    {
        return $this->labels;
    }

    public function axis(): ?TimeAxis
    {
        return $this->axis;
    }

    /** @return list<int>|null */
    public function totals(): ?array
    {
        return $this->totals;
    }

    /** Whether there is nothing to draw: no figure at all, or only zeros on a part-of-whole chart. */
    public function isEmpty(ChartKind $kind): bool
    {
        if ($this->gauge !== null) {
            return false;
        }
        $figures = [];
        foreach ($this->series as $series) {
            foreach ($series['values'] ?? [] as $value) {
                if ($value !== null) {
                    $figures[] = $value;
                }
            }
            foreach ($series['points'] ?? [] as $point) {
                $figures[] = $point['y'];
            }
        }

        return $kind->isPartOfWhole()
            ? array_all($figures, static fn (int|string $figure): bool => self::compare($figure, 0) === 0)
            : $figures === [];
    }

    /**
     * Why the data does not fit a `$kind` chart on a `$xType` axis, if it does not.
     */
    public function problem(?ChartKind $kind, ?XType $xType): ?string
    {
        $labels = $this->labels;
        if ($this->gauge !== null) {
            return $kind === null || $kind === ChartKind::Gauge ? null : "a {$kind->value} chart has series, not a gauge";
        }
        if ($kind === ChartKind::Gauge) {
            return 'a gauge needs value, min and max';
        }
        if ($kind === null) {
            return null;
        }
        if ($this->totals !== null && $kind !== ChartKind::Waterfall) {
            return 'totals are only on a waterfall chart';
        }
        if ($kind === ChartKind::Waterfall) {
            return match (true) {
                count($this->series) > 1 => 'a waterfall chart has at most one series',
                $labels !== null && count($labels) > self::MAX_WATERFALL_LABELS => 'a waterfall chart has at most '.self::MAX_WATERFALL_LABELS.' labels',
                array_any($this->series, static fn (array $series): bool => ! isset($series['values']) || in_array(null, $series['values'], true)) => 'a waterfall series needs values without gaps',
                default => null,
            };
        }
        if ($kind === ChartKind::Scatter) {
            return match (true) {
                $labels !== null => 'a scatter chart has no labels',
                array_any($this->series, static fn (array $series): bool => ! isset($series['points'])) => 'a scatter series needs points',
                default => null,
            };
        }
        if (array_any($this->series, static fn (array $series): bool => ! isset($series['values']))) {
            return "a series of a {$kind->value} chart needs values";
        }
        if ($kind === ChartKind::Radar && $this->series !== [] && $labels !== null && count($labels) < 3) {
            return 'a radar chart needs at least 3 labels';
        }
        if ($kind->isPartOfWhole()) {
            if (count($this->series) > 1) {
                return "a {$kind->value} chart has at most one series";
            }
            if ($labels !== null && count($labels) > self::MAX_PART_LABELS) {
                return "a {$kind->value} chart has at most ".self::MAX_PART_LABELS.' labels';
            }
            foreach ($this->series as $series) {
                foreach ($series['values'] ?? [] as $value) {
                    if ($value !== null && self::compare($value, 0) < 0) {
                        return "{$kind->value} values must not be negative";
                    }
                }
            }
        }
        if (($xType === XType::Date || $xType === XType::Datetime) && $labels !== null) {
            $previous = null;
            foreach ($labels as $label) {
                $ok = $xType === XType::Date ? Validate::date($label) : Validate::instant($label);
                if (! $ok) {
                    return "label `{$label}` is not a {$xType->value}";
                }
                if ($previous !== null && strcmp($label, $previous) <= 0) {
                    return "{$xType->value} labels are not strictly ascending";
                }
                $previous = $label;
            }
        }
        if ($this->axis !== null && $xType !== $this->axis->xType) {
            return "the data is on a {$this->axis->xType->value} axis but the chart's xType is ".($xType ?? XType::Category)->value;
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        if ($this->gauge !== null) {
            return $this->gauge;
        }

        return array_filter([
            'labels' => $this->labels,
            'series' => $this->series,
            'totals' => $this->totals,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @param list<array{string, BigDecimal|int|string|null}> $pairs */
    private function placed(string $key, string $label, array $pairs): self
    {
        if ($this->labels === null) {
            throw new InvalidArgumentException("series `{$key}`: the chart has no labels");
        }
        $index = array_flip($this->labels);
        $figures = array_fill(0, count($this->labels), null);
        $seen = [];
        foreach ($pairs as [$at, $value]) {
            if (! isset($index[$at])) {
                throw new InvalidArgumentException("series `{$key}`: label `{$at}` is not on the chart");
            }
            if (isset($seen[$at])) {
                throw new InvalidArgumentException("series `{$key}`: label `{$at}` is given twice");
            }
            $seen[$at] = true;
            $figures[$index[$at]] = $value === null ? null : self::figureOf($value, "series `{$key}`");
        }

        return (clone $this)->push(['key' => $key, 'label' => $label, 'values' => array_values($figures)]);
    }

    /** @param array{key: string, label: string, values?: list<int|string|null>, points?: list<array{x: int|string, y: int|string}>} $series */
    private function push(array $series): self
    {
        if ($this->gauge !== null) {
            throw new InvalidArgumentException('a gauge has no series');
        }
        Check::identifier($series['key'], 'series key');
        if (array_any($this->series, static fn (array $other): bool => $other['key'] === $series['key'])) {
            throw new InvalidArgumentException("series key `{$series['key']}` is not unique");
        }
        if (! Text::isUtf8($series['label']) || Text::length($series['label']) < 1 || Text::length($series['label']) > self::MAX_LABEL) {
            throw new InvalidArgumentException("series `{$series['key']}` label has 1 to ".self::MAX_LABEL.' characters');
        }
        if (count($series['values'] ?? $series['points'] ?? []) > self::MAX_POINTS) {
            throw new InvalidArgumentException("series `{$series['key']}` has more than ".self::MAX_POINTS.' entries');
        }
        if (count($this->series) === self::MAX_SERIES) {
            throw new InvalidArgumentException('at most '.self::MAX_SERIES.' series');
        }
        $this->series[] = $series;

        return $this;
    }

    private static function label(string $label): string
    {
        if (! Text::isUtf8($label) || Text::length($label) < 1 || Text::length($label) > self::MAX_LABEL) {
            throw new InvalidArgumentException('a chart label has 1 to '.self::MAX_LABEL.' characters');
        }

        return $label;
    }

    /**
     * A figure for `$value`: a safe integer or a canonical decimal string of at most 40
     * characters (D68).
     *
     * @internal
     *
     * @throws InvalidArgumentException
     */
    public static function figureOf(BigDecimal|int|string $value, string $where = 'chart'): int|string
    {
        $figure = self::figure($value, $where);
        if (is_string($figure) && ! Number::isCanonicalDecimal($figure)) {
            throw new InvalidArgumentException("{$where}: `{$figure}` has more than 40 characters");
        }

        return $figure;
    }

    private static function figure(BigDecimal|int|string $value, string $where = 'chart'): int|string
    {
        if (is_string($value) && preg_match('/^-?[0-9]+(\.[0-9]+)?$/D', $value) !== 1) {
            throw new InvalidArgumentException("{$where}: `{$value}` is no decimal number");
        }
        try {
            return Number::figure($value);
        } catch (UnsafeNumber $error) {
            throw new InvalidArgumentException("{$where}: {$error->getMessage()}", 0, $error);
        }
    }

    private static function compare(int|string $a, int|string $b): int
    {
        return BigDecimal::of($a)->compareTo(BigDecimal::of($b));
    }
}
