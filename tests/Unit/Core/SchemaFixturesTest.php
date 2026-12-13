<?php

declare(strict_types=1);

use Xite\Xitekit\Tests\Support\Spec;

/*
 * Every unit fixture validates (or fails) against the vendored schemas as `docs/fixtures.md`
 * says. Invalid fixtures whose rule JSON Schema cannot express (the spec's `check:schema` rules)
 * are listed in `schema-cannot-reject.txt`; the builders reject them instead. The test fails
 * when the list and the schemas drift apart.
 */
it('matches every unit fixture against the vendored schemas', function (): void {
    $listed = array_values(array_filter(
        array_map(trim(...), file(__DIR__.'/../../Support/schema-cannot-reject.txt') ?: []),
        static fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#'),
    ));
    $fixtures = Spec::unitFixtures();
    expect($fixtures)->toHaveCount(1763);

    $problems = [];
    $accepted = [];
    foreach ($fixtures as $fixture) {
        $errors = Spec::errors($fixture['schema'], $fixture['def'], Spec::json('fixtures/'.$fixture['rel']));
        if ($fixture['valid'] && $errors !== []) {
            $problems[] = "{$fixture['rel']} must pass: {$errors[0]}";
        }
        if (! $fixture['valid'] && $errors === []) {
            $accepted[] = $fixture['rel'];
        }
    }
    foreach (array_diff($accepted, $listed) as $rel) {
        $problems[] = "{$rel} must fail";
    }
    foreach (array_diff($listed, $accepted) as $rel) {
        $problems[] = "{$rel} now fails or is gone; drop it from schema-cannot-reject.txt";
    }

    expect($problems)->toBe([]);
});

it('reads the schema patterns the ECMAScript way', function (string $value, bool $valid): void {
    expect(Spec::errors('common', 'localHref', $value) === [])->toBe($valid);
})->with([
    'U+180E in a fragment' => ["/a#\u{180E}x", true],
    'U+3000 after U+180E' => ["/\u{180E}\u{3000}", false],
    'U+FEFF' => ["/a\u{FEFF}", false],
    'U+0085 in a fragment' => ["/a#\u{85}", false],
]);
