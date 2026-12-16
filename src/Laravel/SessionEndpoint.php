<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\Layout\SessionStatus;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\Http\Middleware\IdleTimeout;
use Xite\Xitekit\Laravel\Http\Middleware\Passive;

/**
 * The session endpoint of D244, routed in the `web` group behind {@see IdleTimeout}:
 *
 *     Route::get('/_xk/session', [SessionEndpoint::class, 'status']);
 *     Route::post('/_xk/session', [SessionEndpoint::class, 'keepAlive']);
 *
 * Both answer `sessionStatus` with `Cache-Control: no-store`, `400` without `X-Xitekit`, `401`
 * `{message}` for a guest or an ended session, and `404` while the idle window is off (a renderer
 * then never warns).
 */
final class SessionEndpoint
{
    /** `GET {prefix}/session` (item 2): the seconds left; never extends the session. */
    public function status(Request $request): Response
    {
        $request->attributes->set(Passive::ATTRIBUTE, true);

        return self::answer($request, false);
    }

    /**
     * `POST {prefix}/session` (item 3): the keep-alive the user asks for with "stay signed in".
     * {@see IdleTimeout} counts it as activity, so the answer is the full window. CSRF and the
     * `401` of an ended session run first (the `web` group, {@see Http\Middleware\SessionBeforeCsrf}).
     */
    public function keepAlive(Request $request): Response
    {
        return self::answer($request, true);
    }

    private static function answer(Request $request, bool $extend): Response
    {
        if (trim((string) $request->headers->get(Protocol::HEADER)) !== '1') {
            return Answers::refusal(400);
        }
        $state = $request->attributes->get(IdleTimeout::STATE);
        if (! is_array($state) || ! is_int($state['seconds'] ?? null) || ! is_int($state['now'] ?? null)) {
            return Answers::refusal(404);
        }
        $left = null;
        if ($request->hasSession() && IdleTimeout::signedIn($request->session())) {
            $mark = $state['mark'] ?? null;
            $left = match (true) {
                $extend => $state['seconds'],
                is_int($mark) && $mark <= $state['now'] => $mark + $state['seconds'] - $state['now'],
                default => null,
            };
        }
        $response = $left === null || $left <= 0
            ? new JsonResponse(['message' => 'Unauthenticated.'], 401)
            : new JsonResponse(new SessionStatus($left));
        if ($extend && $response->getStatusCode() === 200) {
            $request->attributes->set(IdleTimeout::KEEP_ALIVE, true);
        }

        return ExactHeaderBag::cacheControl($response, 'no-store');
    }
}
