<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Lint\Json;
use Xite\Xitekit\Core\Lint\Lint;
use Xite\Xitekit\Tests\Support\Spec;

/*
 * Core\Lint carries the spec's `check:schema` rules: no valid unit fixture breaks one, and every
 * invalid fixture JSON Schema accepts (`schema-cannot-reject.txt`) breaks at least one.
 */
function lintRef(array $fixture): string
{
    return $fixture['def'] === null ? $fixture['schema'] : "{$fixture['schema']}#/\$defs/{$fixture['def']}";
}

/** @return list<string> */
function sharedAuthLabels(): array
{
    $en = Spec::json('i18n/en.json');

    return array_values(array_filter(array_keys(get_object_vars($en)), static fn (string $key): bool => str_starts_with($key, 'auth.field.')));
}

it('finds no problem in a valid unit fixture', function (): void {
    $labels = sharedAuthLabels();
    $problems = [];
    foreach (Spec::unitFixtures() as $fixture) {
        if (! $fixture['valid']) {
            continue;
        }
        $found = Lint::problems(lintRef($fixture), Spec::json('fixtures/'.$fixture['rel']), $labels);
        if ($found !== []) {
            $problems[] = "{$fixture['rel']}: {$found[0]}";
        }
    }

    expect($problems)->toBe([]);
});

it('rejects every invalid fixture the schemas accept', function (): void {
    $listed = array_flip(array_values(array_filter(
        array_map(trim(...), file(__DIR__.'/../../Support/schema-cannot-reject.txt') ?: []),
        static fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#'),
    )));
    $labels = sharedAuthLabels();
    $missed = [];
    $checked = 0;
    foreach (Spec::unitFixtures() as $fixture) {
        if ($fixture['valid'] || ! isset($listed[$fixture['rel']])) {
            continue;
        }
        $checked++;
        if (Lint::problems(lintRef($fixture), Spec::json('fixtures/'.$fixture['rel']), $labels) === []) {
            $missed[] = $fixture['rel'];
        }
    }

    expect($checked)->toBe(count($listed))
        ->and($missed)->toBe([]);
});

function chart(string $kind, string $data, string $extra = ''): mixed
{
    return json_decode("{\"chart\": \"{$kind}\", \"data\": {$data}, \"id\": \"c\", \"title\": \"C\", \"type\": \"chart\"{$extra}}");
}

it('reads numbers and keys the JavaScript way', function (mixed $payload, string $ref, bool $valid): void {
    expect(Lint::problems($ref, $payload) === [])->toBe($valid);
})->with([
    'year below 100 is no date' => [chart('line', '{"labels": ["0050-01-01"], "series": [{"key": "a", "label": "A", "values": [1]}]}', ', "xType": "date"'), 'dashboard#/$defs/chart', false],
    'year 2026 is a date' => [chart('line', '{"labels": ["2026-01-01"], "series": [{"key": "a", "label": "A", "values": [1]}]}', ', "xType": "date"'), 'dashboard#/$defs/chart', true],
    'integral float total index' => [chart('waterfall', '{"labels": ["a", "b"], "series": [{"key": "a", "label": "A", "values": [5, 5]}], "totals": [1.0]}'), 'dashboard#/$defs/chart', true],
    'large integral float figures compare exactly' => [chart('gauge', '{"max": 9007199254740991.0, "min": 9007199254740990, "value": 9007199254740990}'), 'dashboard#/$defs/chart', true],
    'repeated series key' => [chart('line', '{"labels": ["x"], "series": [{"key": "1", "label": "A", "values": [1]}, {"key": "1", "label": "B", "values": [1.0]}]}'), 'dashboard#/$defs/chart', false],
]);

it('keeps numeric-string member names as strings', function (): void {
    expect(Json::keys(json_decode('{"1": true, "a": false}')))->toBe(['1', 'a'])
        ->and(Json::id([1.0, -0.0]))->toBe('[1,0]')
        ->and(Json::text(1e15))->toBe('1000000000000000')
        ->and(Json::isInteger(5.0))->toBeTrue()
        ->and(Json::isInteger(5.5))->toBeFalse();
});
