<?php

declare(strict_types=1);

use Xite\Xitekit\Tests\Support\Spec;

it('runs every access case of the pinned spec', function (): void {
    $tests = implode("\n", array_map(
        static fn (string $file): string => (string) file_get_contents($file),
        glob(__DIR__.'/*CasesTest.php') ?: [],
    ));
    $cases = array_map(basename(...), glob(Spec::dir().'/fixtures/access/*', GLOB_ONLYDIR) ?: []);

    // Spec 1.7.0 (D245, D246) lands in parts: these two cases turn green in XIT-560 b and c.
    $pending = ['table-export', 'table-views'];

    expect($cases)->toHaveCount(62)
        ->and(array_values(array_filter($cases, static fn (string $case): bool => ! str_contains($tests, "'{$case}'") && ! str_contains($tests, "/{$case}'"))))->toBe($pending);
});
