<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http\Middleware;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Laravel\TwoFactor;

/**
 * Route middleware for every signed-in route, after `auth` (D76 item 2): the
 * {@see TwoFactor::guard()} of the `TwoFactor` bound in the container
 * (`$this->app->singleton(TwoFactor::class, fn () => TwoFactor::make(...))`).
 */
final class TwoFactorGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        $container = Container::getInstance();
        if (! $container->bound(TwoFactor::class)) {
            throw new LogicException('TwoFactorGuard: bind a TwoFactor in the container');
        }
        $twoFactor = $container->make(TwoFactor::class);

        return $twoFactor->guard($request, $next);
    }
}
