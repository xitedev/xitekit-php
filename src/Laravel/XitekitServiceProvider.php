<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Support\ServiceProvider;

final class XitekitServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/xitekit.php', 'xitekit');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../../config/xitekit.php' => config_path('xitekit.php'),
            ], 'xitekit-config');
        }
    }
}
