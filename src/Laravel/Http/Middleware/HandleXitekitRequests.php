<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\ChangeLog\Origin;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Laravel\ChangeLog\Origins;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\Tables;

/**
 * The Inertia middleware of a xitekit app (in the `web` group): it shares only `xk` (from
 * {@see Pages::shareUsing()}) and `errors` (the session's default bag, one message per key,
 * always sent, `{}` without errors, D33), so pages other than `Xitekit` (error pages, an app's
 * own components) get the shared props too. `Xitekit` pages are rendered by
 * {@see Pages::render()}, which sends its own `xk` and `errors`.
 *
 * The page `url` must be a same-origin `localHref` (`page.schema.json`), but Inertia copies the
 * path and query as sent: {@see self::pageUrl()} percent-encodes what encoding can fix, and
 * {@see RobotsTag} answers `404` for a xitekit page whose `url` is still not a `localHref`.
 */
final class HandleXitekitRequests extends Middleware
{
    /**
     * Runs the page route or `/_xk/` call with its writes logged as `ui` (D249 item 5).
     */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response */
        return Origins::run(Origin::Ui, fn (): mixed => parent::handle($request, $next));
    }

    public function rootView(Request $request): string
    {
        return self::rootViewName();
    }

    public static function rootViewName(): string
    {
        $view = config('xitekit.root_view', 'app');

        return is_string($view) && $view !== '' ? $view : 'app';
    }

    public function urlResolver(): Closure
    {
        return static fn (Request $request): string => self::pageUrl($request);
    }

    /**
     * Inertia's page `url` (path and query, trailing slash kept) with the bytes `localHref`
     * refuses but percent-encoding can fix encoded: a raw backslash in the query, `[ ] " { } | ^`
     * and the backtick, non-ASCII bytes. A `.` or `..` segment, an empty segment or an encoded
     * `/` or `\` stays as it is, for {@see RobotsTag} to refuse.
     */
    public static function pageUrl(Request $request): string
    {
        $path = Str::start(Str::before(Str::after($request->url(), $request->getSchemeAndHttpHost()), '?'), '/');
        if (str_ends_with(Str::before($request->getRequestUri(), '?'), '/')) {
            $path = Str::finish($path, '/');
        }
        // The query as the client sent it: Laravel's `fullUrl()` sorts and re-encodes it.
        $query = Tables::raw($request);
        $url = $query !== '' ? $path.'?'.$query : $path;

        return Href::encodeLocal($url);
    }

    /**
     * Inertia answers an empty `200` with `Redirect::back()` after the page form checked the
     * answer: a page form's submit goes to its own page instead, never to a `Referer`.
     */
    public function onEmptyResponse(Request $request, Response $response): Response
    {
        $form = PageForm::of($request);

        return $form === null ? parent::onEmptyResponse($request, $response) : new RedirectResponse($form['page'], 303);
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
