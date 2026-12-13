<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;
use Xite\Xitekit\Laravel\Pages;

/**
 * The Inertia middleware of a xitekit app (in the `web` group): it shares only `xk` (from
 * {@see Pages::shareUsing()}) and `errors` (the session's default bag, one message per key,
 * always sent, `{}` without errors, D33), so pages other than `Xitekit` (error pages, an app's
 * own components) get the shared props too. `Xitekit` pages are rendered by
 * {@see Pages::render()}, which sends its own `xk` and `errors`.
 */
final class HandleXitekitRequests extends Middleware
{
    public function rootView(Request $request): string
    {
        $view = config('xitekit.root_view', 'app');

        return is_string($view) && $view !== '' ? $view : 'app';
    }

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        $shared = ['errors' => Inertia::always((object) Pages::sessionErrors($request))];
        if (Pages::hasResolver()) {
            $shared['xk'] = static fn (): array => Pages::sharedFor($request)->toArray();
        }

        return $shared;
    }
}
