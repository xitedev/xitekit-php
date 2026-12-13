<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Dashboard;

use Brick\Math\BigDecimal;
use InvalidArgumentException;
use Xite\Xitekit\Core\Chart\ChartData;
use Xite\Xitekit\Core\Chart\ChartHeight;
use Xite\Xitekit\Core\Chart\ChartKind;
use Xite\Xitekit\Core\Chart\ValueFormat;
use Xite\Xitekit\Core\Chart\XType;
use Xite\Xitekit\Core\Chart\XUnit;
use Xite\Xitekit\Core\Chart\YScale;
use Xite\Xitekit\Core\Check;

/**
 * A `chart` widget (D78): data in the page or loaded from a URL (answer
 * `ChartWidgetResponse`). An embedded chart on a time axis takes `xType` and `xUnit` from its
 * data unless `timeAxis()` names them; they must agree.
 */
final class ChartWidget extends Widget
{
    /** Longest axis title. */
    public const int MAX_AXIS_LABEL = 100;

    private string $title;

    private ?string $description = null;

    private ?bool $stacked = null;

    private ?XType $xType = null;

    private ?XUnit $xUnit = null;

    private ?string $xLabel = null;

    private ?string $yLabel = null;

    private ?ChartHeight $height = null;

    private ?bool $legend = null;

    private ?ValueFormat $valueFormat = null;

    private ?YScale $yScale = null;

    private int|string|null $yMin = null;

    private int|string|null $yMax = null;

    private ?int $refreshMs = null;

    /** @internal use `Widget::chart()` or `lazyChart()` */
    public function __construct(string $id, string $title, public readonly ChartKind $kind, private readonly ?ChartData $data, private readonly ?string $url)
    {
        parent::__construct($id);
        self::oneSource($data, $url);
        $this->title = Check::title($title, "chart `{$id}` title");
    }

    public function description(string $description): self
    {
        $this->description = Check::plainText($description, "chart `{$this->id}` description");

        return $this;
    }

    /** Stack the series (line, area and bar charts). */
    public function stacked(): self
    {
        if (! $this->kind->stackable()) {
            throw new InvalidArgumentException("chart `{$this->id}`: a {$this->kind->value} chart is not stacked");
        }
        $this->stacked = true;

        return $this;
    }

    /** A time axis: `date` (by day to year) or `datetime` (any unit); category charts only. */
    public function timeAxis(XType $xType, ?XUnit $unit = null): self
    {
        $this->xType = $xType;
        $this->xUnit = $unit;

        return $this;
    }

    public function axisLabels(string $x, string $y): self
    {
        $this->xLabel = $this->axisLabel('xLabel', $x);
        $this->yLabel = $this->axisLabel('yLabel', $y);

        return $this;
    }

    public function xLabel(string $label): self
    {
        $this->xLabel = $this->axisLabel('xLabel', $label);

        return $this;
    }

    public function yLabel(string $label): self
    {
        $this->yLabel = $this->axisLabel('yLabel', $label);

        return $this;
    }

    /** How the value axis is fitted (unstacked line and scatter charts). */
    public function yScale(YScale $scale): self
    {
        $this->yScale = $scale;

        return $this;
    }

    public function yMin(BigDecimal|int|string $value): self
    {
        $this->yMin = ChartData::figureOf($value, "chart `{$this->id}` yMin");

        return $this;
    }

    public function yMax(BigDecimal|int|string $value): self
    {
        $this->yMax = ChartData::figureOf($value, "chart `{$this->id}` yMax");

        return $this;
    }

    public function height(ChartHeight $height): self
    {
        $this->height = $height;

        return $this;
    }

    public function legend(bool $legend): self
    {
        $this->legend = $legend;

        return $this;
    }

    public function valueFormat(ValueFormat $format): self
    {
        $this->valueFormat = $format;

        return $this;
    }

    /** Reload a lazy chart every `$ms` milliseconds while the page is visible (D78, D110). */
    public function refreshMs(int $ms): self
    {
        if ($this->url === null) {
            throw new InvalidArgumentException("chart `{$this->id}`: refreshMs is only on a lazy chart (D110)");
        }
        $this->refreshMs = self::refresh($ms);

        return $this;
    }

    /**
     * Whether the chart is embedded with nothing to draw (a detail page leaves such a block out).
     *
     * @internal
     */
    public function isEmpty(): bool
    {
        return $this->data !== null && $this->data->isEmpty($this->kind);
    }

    protected function type(): string
    {
        return 'chart';
    }

    protected function body(): array
    {
        [$xType, $xUnit] = $this->axis();
        $this->check($xType, $xUnit);

        return self::compact([
            'title' => $this->title,
            'description' => $this->description,
            'chart' => $this->kind->value,
            'stacked' => $this->stacked,
            'xType' => $xType?->value,
            'xUnit' => $xUnit?->value,
            'xLabel' => $this->xLabel,
            'yLabel' => $this->yLabel,
            'height' => $this->height?->value,
            'legend' => $this->legend,
            'valueFormat' => $this->valueFormat?->toArray(),
            'yScale' => $this->yScale?->value,
            'yMin' => $this->yMin,
            'yMax' => $this->yMax,
            'data' => $this->data?->toArray(),
            'url' => $this->url,
            'refreshMs' => $this->refreshMs,
        ]);
    }

    /** @return array{0: ?XType, 1: ?XUnit} */
    private function axis(): array
    {
        $fromData = $this->data?->axis();
        if ($fromData !== null && (($this->xType !== null && $this->xType !== $fromData->xType) || ($this->xUnit !== null && $this->xUnit !== $fromData->unit))) {
            throw new InvalidArgumentException("chart `{$this->id}`: the data is on a {$fromData->xType->value} axis by {$fromData->unit->value}; timeAxis must match it or be left out");
        }
        if ($fromData !== null) {
            return [$this->xType ?? $fromData->xType, $this->xUnit ?? $fromData->unit];
        }

        return [$this->xType, $this->xUnit];
    }

    private function check(?XType $xType, ?XUnit $xUnit): void
    {
        $where = "chart `{$this->id}`";
        if ($xType !== null && ! $this->kind->isCategory()) {
            throw new InvalidArgumentException("{$where}: a {$this->kind->value} chart has no xType");
        }
        if ($xUnit !== null) {
            if ($xType === XType::Date && $xUnit === XUnit::Hour) {
                throw new InvalidArgumentException("{$where}: xUnit hour needs xType datetime");
            }
            if ($xType !== XType::Date && $xType !== XType::Datetime) {
                throw new InvalidArgumentException("{$where}: xUnit needs xType date or datetime");
            }
        }
        if (($this->xLabel !== null || $this->yLabel !== null) && ! $this->kind->hasAxisTitles()) {
            throw new InvalidArgumentException("{$where}: a {$this->kind->value} chart has no axis titles");
        }
        $this->checkValueAxis($where);
        if ($this->data !== null) {
            $problem = $this->data->problem($this->kind, $xType);
            if ($problem !== null) {
                throw new InvalidArgumentException("{$where}: {$problem}");
            }
        }
    }

    private function checkValueAxis(string $where): void
    {
        if ($this->yScale === null && $this->yMin === null && $this->yMax === null) {
            return;
        }
        $fitted = ($this->kind === ChartKind::Line && $this->stacked !== true) || $this->kind === ChartKind::Scatter;
        if (! $fitted) {
            throw new InvalidArgumentException("{$where}: yScale, yMin and yMax are for unstacked line and scatter charts");
        }
        if ($this->yMin !== null && $this->yMax !== null && ! BigDecimal::of($this->yMin)->isLessThan($this->yMax)) {
            throw new InvalidArgumentException("{$where}: yMin is not below yMax");
        }
        if ($this->yScale === YScale::Zero) {
            if ($this->yMin !== null) {
                throw new InvalidArgumentException("{$where}: yScale zero takes no yMin");
            }
            if ($this->yMax !== null && ! BigDecimal::of($this->yMax)->isPositive()) {
                throw new InvalidArgumentException("{$where}: yMax with yScale zero is not above zero");
            }
        }
    }

    private function axisLabel(string $what, string $label): string
    {
        return Check::text($label, self::MAX_AXIS_LABEL, "chart `{$this->id}` {$what}");
    }
}
