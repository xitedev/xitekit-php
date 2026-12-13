<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Kernel;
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
        SessionBeforeCsrf::guests(Protocol::prefix());
        SessionBeforeCsrf::guards();
        $this->app->make(SecurityHeadersPolicy::class);
        if (! $this->app->runningInConsole() && config('xitekit.check_install', true) !== false) {
            $this->app->booted(function (): void {
                $problems = self::kernelProblems($this->app->make(KernelContract::class));
                if ($problems !== []) {
                    throw new \LogicException('xitekit: '.implode('; ', $problems).' (see XitekitServiceProvider::middleware)');
                }
            });
        }
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../../config/xitekit.php' => config_path('xitekit.php'),
            ], 'xitekit-config');
        }
    }

    /**
     * The adapter's middleware, from `bootstrap/app.php`:
     * `->withMiddleware(fn (Middleware $middleware) => XitekitServiceProvider::middleware($middleware))`.
     * Global and first: {@see SecurityHeaders} (so every answer carries them, the refusals of
     * Laravel's own global middleware included) and {@see RequireXitekitHeader} (before
     * routing). Web: {@see SessionBeforeCsrf} in place of `PreventRequestForgery`, and
     * {@see IgnoreErrorBag} first. The provider refuses to serve requests without them unless
     * `xitekit.check_install` is `false`.
     */
    public static function middleware(Middleware $middleware): void
    {
        $middleware->prepend([SecurityHeaders::class, RequireXitekitHeader::class]);
        $middleware->web(prepend: [IgnoreErrorBag::class], replace: [PreventRequestForgery::class => SessionBeforeCsrf::class]);
    }

    /** @return list<string> */
    private static function kernelProblems(object $kernel): array
    {
        return $kernel instanceof Kernel ? self::installProblems($kernel) : ['the HTTP kernel is not Laravel\'s'];
    }

    /**
     * What is missing from `$kernel` for the adapter's guarantees.
     *
     * @return list<string>
     */
    public static function installProblems(Kernel $kernel): array
    {
        $problems = [];
        $global = array_values($kernel->getGlobalMiddleware());
        if (($global[0] ?? null) !== SecurityHeaders::class) {
            $problems[] = 'SecurityHeaders is not the first global middleware';
        }
        if (! in_array(RequireXitekitHeader::class, $global, true)) {
            $problems[] = 'RequireXitekitHeader is not global middleware';
        }
        $web = $kernel->getMiddlewareGroups()['web'] ?? [];
        if (! in_array(SessionBeforeCsrf::class, $web, true)) {
            $problems[] = 'the web group has no SessionBeforeCsrf';
        }
        if (in_array(PreventRequestForgery::class, $web, true)) {
            $problems[] = 'the web group still has PreventRequestForgery';
        }

        return $problems;
    }
}
