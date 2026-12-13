<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Xite\Xitekit\Laravel\Http\Middleware\IgnoreErrorBag;
use Xite\Xitekit\Laravel\Http\Middleware\RequireXitekitHeader;
use Xite\Xitekit\Laravel\Http\Middleware\SecurityHeaders;
use Xite\Xitekit\Laravel\Http\Middleware\SessionBeforeCsrf;

/** Installs the adapter's middleware into the test application as an app's bootstrap would. */
final class AdapterApp
{
    public static function install(): void
    {
        $kernel = app(Kernel::class);
        $kernel->pushMiddleware(SecurityHeaders::class);
        $kernel->pushMiddleware(RequireXitekitHeader::class);
        app(Router::class)->middlewareGroup('web', [
            IgnoreErrorBag::class,
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            EnforcedCsrf::class,
            SessionBeforeCsrf::class,
            SubstituteBindings::class,
        ]);
    }
}
