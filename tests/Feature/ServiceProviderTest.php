<?php

declare(strict_types=1);

it('boots the service provider in the workbench app', function (): void {
    expect(config('xitekit'))->toBeArray();
});
