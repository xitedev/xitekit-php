<?php

declare(strict_types=1);

use Xite\Xitekit\Laravel\XitekitServiceProvider;

it('registers the service provider for package discovery', function (): void {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($composer['extra']['laravel']['providers'])->toBe([XitekitServiceProvider::class]);
});
