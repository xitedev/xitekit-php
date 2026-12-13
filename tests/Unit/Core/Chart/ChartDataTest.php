<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Chart\ChartData;
use Xite\Xitekit\Core\Chart\ChartKind;
use Xite\Xitekit\Core\Chart\ChartWidgetResponse;
use Xite\Xitekit\Core\Chart\TimeAxis;
use Xite\Xitekit\Core\Chart\ValueFormat;
use Xite\Xitekit\Core\Chart\WaterfallStep;
use Xite\Xitekit\Core\Chart\XType;
use Xite\Xitekit\Core\Chart\XUnit;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Tests\Support\Spec;

function chWire(mixed $value): mixed
{
    return CanonicalJson::decode(CanonicalJson::encode($value));
}

describe('time axes', function (): void {
    it('cuts date buckets from their first day', function (Closure $axis, array $labels): void {
        expect($axis()->labels)->toBe($labels);
    })->with([
        'days' => [fn () => TimeAxis::days('2026-12-30', '2027-01-02'), ['2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02']],
        'weeks from Monday' => [fn () => TimeAxis::weeks('2026-12-02', '2026-12-14'), ['2026-11-30', '2026-12-07', '2026-12-14']],
        'months' => [fn () => TimeAxis::months('2026-11-15', '2027-01-31'), ['2026-11-01', '2026-12-01', '2027-01-01']],
        'quarters' => [fn () => TimeAxis::quarters('2026-05-20', '2026-12-01'), ['2026-04-01', '2026-07-01', '2026-10-01']],
        'years' => [fn () => TimeAxis::years('2025-06-01', '2026-01-01'), ['2025-01-01', '2026-01-01']],
        'hours' => [fn () => TimeAxis::hours('2026-12-31T22:30:00Z', '2027-01-01T00:00:00Z'), ['2026-12-31T22:00:00Z', '2026-12-31T23:00:00Z', '2027-01-01T00:00:00Z']],
    ]);

    it('refuses bad ranges', function (Closure $axis): void {
        expect($axis)->toThrow(InvalidArgumentException::class);
    })->with([
        'reversed' => [fn () => TimeAxis::days('2026-12-02', '2026-12-01')],
        'not a date' => [fn () => TimeAxis::days('2026-02-30', '2026-03-01')],
        'too many' => [fn () => TimeAxis::days('2020-01-01', '2026-01-01')],
        'offset instant' => [fn () => TimeAxis::hours('2026-12-01T00:00:00+02:00', '2026-12-01T01:00:00Z')],
        'too many hours' => [fn () => TimeAxis::hours('2026-01-01T00:00:00Z', '2026-03-01T00:00:00Z')],
    ]);

    it('puts figures into their buckets with gaps as null', function (): void {
        $data = ChartData::over(TimeAxis::weeks('2026-12-01', '2026-12-20'))
            ->seriesAt('orders', 'Orders', [['2026-12-02', 3], ['2026-12-15', '2.50']]);
        expect(chWire($data->toArray()))->toEqual(CanonicalJson::decode('{"labels": ["2026-11-30", "2026-12-07", "2026-12-14"], "series": [{"key": "orders", "label": "Orders", "values": [3, null, "2.5"]}]}'))
            ->and(fn () => ChartData::over(TimeAxis::days('2026-12-01', '2026-12-02'))->seriesAt('a', 'A', [['2026-12-01T00:00:00Z', 1]]))->toThrow(InvalidArgumentException::class)
            ->and(fn () => ChartData::over(TimeAxis::days('2026-12-01', '2026-12-02'))->seriesAt('a', 'A', [['2026-12-01', 1], ['2026-12-01', 2]]))->toThrow(InvalidArgumentException::class);
    });
});

describe('data', function (): void {
    it('rebuilds the spec fixtures of lazy chart answers', function (string $file, Closure $build): void {
        expect(chWire($build()))->toEqual(Spec::json("fixtures/dashboard/defs/chartWidgetResponse/valid/{$file}.json"));
    })->with([
        'empty' => ['empty', fn () => ChartWidgetResponse::of(ChartKind::Line, ChartData::none())],
        'gauge' => ['gauge', fn () => ChartWidgetResponse::of(ChartKind::Gauge, ChartData::gauge('72.50', 0, 100))],
        'series' => ['series', fn () => ChartWidgetResponse::of(ChartKind::Line, ChartData::over(TimeAxis::hours('2026-12-06T00:00:00Z', '2026-12-06T05:00:00Z'))
            ->seriesAt('orders', 'Orders', [['2026-12-06T00:10:00Z', 12], ['2026-12-06T01:00:00Z', 18], ['2026-12-06T02:00:00Z', '15.5'], ['2026-12-06T03:00:00Z', 22], ['2026-12-06T05:00:00Z', 30]])
            ->values('returns', 'Returns', [1, 2, 0, 3, 1, 2])
            ->color('orders', 'primary')->color('returns', 'danger'))],
        'waterfall' => ['waterfall', fn () => ChartWidgetResponse::of(ChartKind::Waterfall, ChartData::waterfall('price', 'Price', [
            WaterfallStep::change('Base', 100), WaterfallStep::change('Brand', '12.5'), WaterfallStep::change('Condition', '-8.25'),
            WaterfallStep::total('Subtotal'), WaterfallStep::change('Rounding', '-0.25'), WaterfallStep::total('Result'),
        ]))],
    ]);

    it('refuses what the builders can catch at once', function (Closure $build): void {
        expect($build)->toThrow(InvalidArgumentException::class);
    })->with([
        'duplicate labels' => [fn () => ChartData::categories(['a', 'a'])],
        'long label' => [fn () => ChartData::categories([str_repeat('a', 201)])],
        'length mismatch' => [fn () => ChartData::categories(['a', 'b'])->values('s', 'S', [1])],
        'values without labels' => [fn () => ChartData::none()->values('s', 'S', [1])],
        'duplicate key' => [fn () => ChartData::categories(['a'])->values('s', 'S', [1])->values('s', 'T', [2])],
        'bad key' => [fn () => ChartData::categories(['a'])->values('S!', 'S', [1])],
        'unsafe' => [fn () => ChartData::categories(['a'])->values('s', 'S', [2 ** 53])],
        'not a number' => [fn () => ChartData::categories(['a'])->values('s', 'S', ['1e3'])],
        'css color' => [fn () => ChartData::categories(['a'])->values('s', 'S', [1])->color('s', '#fff')],
        'unknown series color' => [fn () => ChartData::categories(['a'])->color('s', 'primary')],
        'gauge min above max' => [fn () => ChartData::gauge(1, 5, 2)],
        'gauge value outside' => [fn () => ChartData::gauge(10, 0, 5)],
        'unknown label' => [fn () => ChartData::categories(['a'])->seriesByLabel('s', 'S', ['b' => 1])],
        '21 series' => [function () {
            $data = ChartData::categories(['a']);
            foreach (range(1, 21) as $i) {
                $data = $data->values("s{$i}", 'S', [1]);
            }
        }],
    ]);

    it('refuses data that does not fit the kind', function (ChartKind $kind, Closure $data, ?XType $xType = null): void {
        expect(fn () => ChartWidgetResponse::of($kind, $data(), $xType)->toArray())->toThrow(InvalidPayload::class);
    })->with([
        'pie negative' => [ChartKind::Pie, fn () => ChartData::parts('s', 'S', ['a' => 1, 'b' => -1])],
        'pie two series' => [ChartKind::Pie, fn () => ChartData::parts('s', 'S', ['a' => 1])->values('t', 'T', [2])],
        'radar two labels' => [ChartKind::Radar, fn () => ChartData::categories(['a', 'b'])->values('s', 'S', [1, 2])],
        'waterfall gap' => [ChartKind::Waterfall, fn () => ChartData::categories(['a', 'b'])->values('s', 'S', [1, null])],
        'totals on bar' => [ChartKind::Bar, fn () => ChartData::waterfall('s', 'S', [WaterfallStep::change('a', 1), WaterfallStep::total('t')])],
        'gauge on line' => [ChartKind::Line, fn () => ChartData::gauge(1, 0, 2)],
        'scatter with values' => [ChartKind::Scatter, fn () => ChartData::categories(['a'])->values('s', 'S', [1])],
        'date axis as category' => [ChartKind::Line, fn () => ChartData::over(TimeAxis::days('2026-12-01', '2026-12-02')), XType::Category],
        'unsorted dates' => [ChartKind::Line, fn () => ChartData::categories(['2026-12-02', '2026-12-01']), XType::Date],
    ]);

    it('places by label and keeps every built value apart (review)', function (): void {
        $base = ChartData::categories(['a', 'b', 'c']);
        $one = $base->seriesByLabel('s', 'S', ['c' => 3, 'a' => '1.50']);
        $two = $base->values('t', 'T', [1, 2, 3]);
        expect(chWire($one->toArray()))->toEqual(CanonicalJson::decode('{"labels": ["a", "b", "c"], "series": [{"key": "s", "label": "S", "values": ["1.5", null, 3]}]}'))
            ->and($two->toArray()['series'])->toHaveCount(1)
            ->and($base->toArray()['series'])->toBe([]);
        $hours = ChartData::over(TimeAxis::hours('2026-12-01T00:00:00Z', '2026-12-01T01:00:00Z'))
            ->seriesAt('s', 'S', [[new DateTimeImmutable('2026-12-01T03:30:00+02:00'), 5]]);
        $days = ChartData::over(TimeAxis::days('2026-12-01', '2026-12-02'))->seriesAt('s', 'S', [[new DateTimeImmutable('2026-12-02 23:00', new DateTimeZone('Europe/Kyiv')), 1]]);
        expect($hours->toArray()['series'][0]['values'])->toBe([null, 5])
            ->and($days->toArray()['series'][0]['values'])->toBe([null, 1])
            ->and(fn () => ChartData::waterfall('w', 'W', [WaterfallStep::change('a', 2 ** 52), WaterfallStep::change('b', 2 ** 52), WaterfallStep::total('t')]))->toThrow(InvalidArgumentException::class)
            ->and(fn () => WaterfallStep::change('a', 'abc'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => ChartData::categories(['a'])->values('s', 'S', ['0.'.str_repeat('0', 45).'1']))->toThrow(InvalidArgumentException::class)
            ->and(TimeAxis::weeks('0001-01-03', '0001-01-10')->labels)->toBe(['0001-01-01', '0001-01-08'])
            ->and(fn () => ChartWidgetResponse::of(ChartKind::Line, ChartData::over(TimeAxis::hours('2026-12-01T00:00:00Z', '2026-12-01T01:00:00Z')), XType::Date)->toArray())->toThrow(InvalidPayload::class);
    });

    it('tells empty charts apart', function (): void {
        expect(ChartData::parts('s', 'S', ['a' => 0, 'b' => '0.0'])->isEmpty(ChartKind::Pie))->toBeTrue()
            ->and(ChartData::categories(['a'])->values('s', 'S', [0])->isEmpty(ChartKind::Bar))->toBeFalse()
            ->and(ChartData::categories(['a'])->values('s', 'S', [null])->isEmpty(ChartKind::Bar))->toBeTrue()
            ->and(ChartData::gauge(0, 0, 1)->isEmpty(ChartKind::Gauge))->toBeFalse();
        $scatter = ChartData::scatter()->points('p', 'P', [[1, '2.5'], [-3, 4]]);
        expect(chWire(ChartWidgetResponse::of(ChartKind::Scatter, $scatter)))->toEqual(CanonicalJson::decode('{"series": [{"key": "p", "label": "P", "points": [{"x": 1, "y": "2.5"}, {"x": -3, "y": 4}]}]}'));
    });

    it('writes value formats', function (): void {
        expect(ValueFormat::percent()->decimals(1)->toArray())->toBe(['style' => 'percent', 'decimals' => 1])
            ->and(ValueFormat::money('UAH')->toArray())->toBe(['style' => 'money', 'currency' => 'UAH'])
            ->and(fn () => ValueFormat::number()->decimals(7))->toThrow(InvalidArgumentException::class)
            ->and(ValueFormat::money('UAH')->decimals(2)->toArray())->toBe(['style' => 'money', 'currency' => 'UAH', 'decimals' => 2])
            ->and(TimeAxis::days('2026-12-01', '2026-12-01')->unit)->toBe(XUnit::Day);
    });
});
