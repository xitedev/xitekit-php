<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\ServiceProvider;
use Xite\Xitekit\Laravel\Http\Middleware\IgnoreErrorBag;
use Xite\Xitekit\Laravel\Http\Middleware\RequireXitekitHeader;
use Xite\Xitekit\Laravel\Http\Middleware\SecurityHeaders;
use Xite\Xitekit\Laravel\Http\Middleware\SessionBeforeCsrf;

final class XitekitServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/xitekit.php', 'xitekit');
        $this->app->singleton(SecurityHeadersPolicy::class, static function (): SecurityHeadersPolicy {
            $config = config('xitekit.security_headers', []);
            if (! is_array($config)) {
                throw new \InvalidArgumentException('xitekit.security_headers must be an array');
            }
            /** @var array<string, mixed> $config */

            return SecurityHeadersPolicy::fromConfig($config);
        });
    }

    public function boot(): void
    {
        // A broken setting fails at start-up, not on the first request.
        Protocol::prefix();
        $this->app->make(SecurityHeadersPolicy::class);
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../../config/xitekit.php' => config_path('xitekit.php'),
            ], 'xitekit-config');
        }
    }

    /**
     * The adapter's middleware, from `bootstrap/app.php`:
     * `->withMiddleware(fn (Middleware $middleware) => XitekitServiceProvider::middleware($middleware))`.
     * Global: {@see SecurityHeaders} (so every answer carries them) and {@see RequireXitekitHeader}
     * (before routing). Web: {@see SessionBeforeCsrf} in place of `PreventRequestForgery`, and
     * {@see IgnoreErrorBag} first.
     */
    public static function middleware(Middleware $middleware): void
    {
        $middleware->append([SecurityHeaders::class, RequireXitekitHeader::class]);
        $middleware->web(prepend: [IgnoreErrorBag::class], replace: [PreventRequestForgery::class => SessionBeforeCsrf::class]);
    }
}
