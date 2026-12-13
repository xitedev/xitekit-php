<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use InvalidArgumentException;
use Xite\Xitekit\Core\Chart\ChartWidgetResponse;
use Xite\Xitekit\Core\Dashboard\StatContent;
use Xite\Xitekit\Core\Dashboard\TableWidgetResponse;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Laravel\Http\BareRefusal;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\Http\Middleware\Passive;

/**
 * Answers whose headers the contract pins: a lazy widget's figures and the sign-out redirect.
 */
final class Answers
{
    private function __construct() {}

    /**
     * The answer of a lazy stat's or chart's `GET {url}` (D56, D78, D110, D167): the bare JSON
     * answer, exactly `Cache-Control: no-store`, and passive, so a refresh never extends an idle
     * session. A failed refresh is not passive this way: list every widget URL in
     * `xitekit.idle.passive_paths` too. Re-check the widget's ability and scope on every request
     * before computing the figure.
     *
     * @throws InvalidArgumentException when the answer breaks the contract (nothing is sent)
     */
    public static function widget(Request $request, StatContent|ChartWidgetResponse $answer): JsonResponse
    {
        $response = new JsonResponse($answer->toArray());
        $request->attributes->set(Passive::ATTRIBUTE, true);
        ExactHeaderBag::cacheControl($response, 'no-store');

        return $response;
    }

    /**
     * The answer of a lazy table widget's `GET {url}` (D17, D167): the table and its page as
     * JSON with exactly `Cache-Control: no-store`, since the rows come from the actor's scope.
     * Not passive: paging and sorting are the actor's own actions. Re-check the widget's
     * ability and scope on every request before reading the rows.
     *
     * @throws InvalidPayload when the answer breaks the contract (nothing is sent)
     */
    public static function tableWidget(TableWidgetResponse $answer): JsonResponse
    {
        $response = new JsonResponse($answer->toArray());
        ExactHeaderBag::cacheControl($response, 'no-store');

        return $response;
    }

    /**
     * A bare refusal (D130, D157): `$status` with no body, no `Content-Type` and exactly
     * `Cache-Control: no-store`, for refusals that must tell nothing but their status (a detail
     * page with a page ability, its activity calls). Return it from the handler; an aborted
     * request renders the error page instead.
     *
     * @throws InvalidArgumentException for a status that is no client error
     */
    public static function refusal(int $status): BareRefusal
    {
        return new BareRefusal($status);
    }

    /**
     * The answer after signing out (D82, D163): a `303` to the same-origin page `$to` with
     * `Clear-Site-Data: "cache"`, and the Inertia history cleared on the next page. Sign the
     * actor out and invalidate the session first.
     *
     * @throws InvalidArgumentException when `$to` is not a same-origin `localHref` (never an open redirect)
     */
    public static function signedOut(string $to): RedirectResponse
    {
        if (! Href::isLocal($to)) {
            throw new InvalidArgumentException('signedOut: the target is not a localHref');
        }
        Inertia::clearHistory();
        $response = new RedirectResponse($to, 303);
        $response->headers->set('Clear-Site-Data', '"cache"');

        return $response;
    }
}
