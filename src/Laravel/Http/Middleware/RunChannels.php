<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\Notifications;
use Xite\Xitekit\Laravel\Runs;

/**
 * Route middleware `xitekit.run-channels` for the broadcasting auth route (D82, D132):
 * `Broadcast::routes(['middleware' => ['web', 'auth', 'xitekit.run-channels']])`. A request
 * whose `channel_name` is not text, or names a run channel (`xk.run.` anywhere, any case) that is not
 * exactly `private-xk.run.{runId}` of a run this actor started in this login session
 * ({@see Runs::ownsChannel()}), or names a notifications channel (`xk.notifications.`
 * anywhere, any case) that is not exactly the signed-in actor's own (D137,
 * {@see Notifications::ownsChannel()} with {@see Notifications::keyOf()}), gets a bare `403`:
 * Laravel's broadcaster strips `presence-`, `private-` and `private-encrypted-` before it
 * matches a channel, so it must not decide alone. Every answer of the route is `no-store`.
 */
final class RunChannels
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        // Channel authorization is never the actor's activity (D244 item 5).
        $request->attributes->set(Passive::ATTRIBUTE, true);
        $name = $request->input('channel_name');
        if (! is_string($name)
            || (stripos($name, 'xk.run.') !== false && ! Runs::ownsChannel($request, $name))
            || (stripos($name, 'xk.notifications.') !== false && ! Notifications::ownsChannel($name, Notifications::keyOf($request)))) {
            return ExactHeaderBag::cacheControl(new JsonResponse(['message' => 'This action is unauthorized.'], 403), 'no-store');
        }

        return ExactHeaderBag::cacheControl($next($request), 'no-store');
    }
}
