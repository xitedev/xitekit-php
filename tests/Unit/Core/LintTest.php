<?php

declare(strict_types=1);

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
