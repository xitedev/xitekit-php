<?php

declare(strict_types=1);

use Xite\Xitekit\Tests\Support\Spec;

// access/change-log (D249) runs once the change-log reader lands (XIT-575 part c).
const PENDING_CASES = ['change-log'];

it('runs every access case of the pinned spec', function (): void {
    $tests = implode("\n", array_map(
        static fn (string $file): string => (string) file_get_contents($file),
        glob(__DIR__.'/*CasesTest.php') ?: [],
    ));
    $cases = array_map(basename(...), glob(Spec::dir().'/fixtures/access/*', GLOB_ONLYDIR) ?: []);

    expect($cases)->toHaveCount(63)
        ->and(array_values(array_filter(array_diff($cases, PENDING_CASES), static fn (string $case): bool => ! str_contains($tests, "'{$case}'") && ! str_contains($tests, "/{$case}'"))))->toBe([]);
});
