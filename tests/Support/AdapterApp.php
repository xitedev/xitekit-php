<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\Facades\View;
use Xite\Xitekit\Laravel\Http\Middleware\SessionBeforeCsrf;
use Xite\Xitekit\Laravel\XitekitServiceProvider;

/**
 * Installs the adapter's middleware into the test application the way an app's
 * `bootstrap/app.php` does: Laravel's default stack through {@see XitekitServiceProvider::middleware()}.
 * {@see EnforcedCsrf} goes right before {@see SessionBeforeCsrf} so CSRF is checked under PHPUnit.
 */
final class AdapterApp
{
    public static function install(): void
    {
        $middleware = new Middleware;
        XitekitServiceProvider::middleware($middleware);
        $groups = $middleware->getMiddlewareGroups();
        $web = $groups['web'];
        $at = array_search(SessionBeforeCsrf::class, $web, true);
        assert(is_int($at));
        array_splice($web, $at, 0, [EnforcedCsrf::class]);
        $groups['web'] = $web;

        View::addLocation(__DIR__.'/../../workbench/resources/views');

        $kernel = app(KernelContract::class);
        assert($kernel instanceof Kernel);
        $kernel->setGlobalMiddleware($middleware->getGlobalMiddleware());
        $kernel->setMiddlewareGroups($groups);
        $kernel->setMiddlewareAliases($middleware->getMiddlewareAliases());
        foreach ($middleware->getMiddlewarePriorityPrepends() as $prepend => $before) {
            $kernel->addToMiddlewarePriorityBefore($before, $prepend);
        }
        foreach ($middleware->getMiddlewarePriorityAppends() as $append => $after) {
            $kernel->addToMiddlewarePriorityAfter($after, $append);
        }
    }
}
