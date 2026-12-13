<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Chart;

use JsonSerializable;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Lint\Lint;

/**
 * The answer of a lazy chart widget's URL (`dashboard.schema.json#/$defs/chartWidgetResponse`):
 * its data, checked against the widget's kind and axis. Send it with `Cache-Control: no-store`
 * when the widget refreshes (D167).
 */
final readonly class ChartWidgetResponse implements JsonSerializable
{
    private function __construct(public ChartData $data, private ?ChartKind $kind, private ?XType $xType) {}

    /** The data for a chart of `$kind`; the axis type comes from the data's time axis. */
    public static function of(ChartKind $kind, ChartData $data, ?XType $xType = null): self
    {
        return new self($data, $kind, $xType ?? $data->axis()?->xType);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidPayload
     */
    public function toArray(): array
    {
        $problem = $this->data->problem($this->kind, $this->xType);
        if ($problem !== null) {
            throw new InvalidPayload("lazy chart: {$problem}");
        }
        $payload = $this->data->toArray();
        $lint = Lint::problems('dashboard#/$defs/chartWidgetResponse', CanonicalJson::decode(CanonicalJson::encode($payload)));
        if ($lint !== []) {
            throw new InvalidPayload($lint[0]);
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
