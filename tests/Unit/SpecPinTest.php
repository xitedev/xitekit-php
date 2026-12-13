<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Spec;

it('pins the spec version of spec.lock and the vendored spec', function (): void {
    $root = dirname(__DIR__, 2);
    $lock = json_decode((string) file_get_contents($root.'/spec.lock'), true, flags: JSON_THROW_ON_ERROR);

    expect($lock['version'])->toBe(Spec::VERSION)
        ->and(trim((string) file_get_contents($root.'/spec/SPEC_VERSION')))->toBe(Spec::VERSION);
});
