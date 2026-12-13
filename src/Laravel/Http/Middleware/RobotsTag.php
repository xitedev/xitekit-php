<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Laravel\DocumentHead;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\Protocol;

/**
 * `X-Robots-Tag: noindex, nofollow` where D125 and D163 require it (global, right after
 * {@see SecurityHeaders}): every answer under the protocol prefix, every redirect and error
 * that is not a page, every `app` and `auth` page (Inertia visit or first visit, a partial
 * reload included) and every `guest` page whose head says `robots: noindex`. A `guest` page
 * without `head` or `robots` keeps what the app sent. An Inertia answer whose page cannot be
 * read gets the header too. A page whose head breaks a rule answers `500`.
 *
 * It also refuses, with `404`, a `Xitekit` or `XitekitError` page whose `url` is not a
 * same-origin `localHref` (a `.`, `..` or empty segment, `%2e`, `%2f`, `%5c`, a backslash: the
 * router may still route them), so no page breaks `page.schema.json` that way.
 */
final class RobotsTag
{
    private const string PAGE_SCRIPT = '~<script data-page="[^"]*" type="application/json">(.*?)</script>~s';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        assert($response instanceof Response);
        if (Protocol::requestUnder(Protocol::prefix(), $request)) {
            return self::noindex($response);
        }
        $page = self::page($response);
        if ($page === false && $request->attributes->get(Pages::RENDERED) === true) {
            // A xitekit page whose body cannot be read here (a `HEAD`, an SSR document): fail closed.
            return self::noindex($response);
        }
        if ($page === false) {
            return $response->getStatusCode() >= 300 ? self::noindex($response) : $response;
        }
        if ($page === null) {
            return self::noindex($response);
        }
        if (in_array($page['component'] ?? null, [Page::COMPONENT, Page::ERROR_COMPONENT], true)
            && ! (is_string($page['url'] ?? null) && Href::isLocal($page['url']))) {
            return self::noindex(new JsonResponse(['message' => 'Not Found'], 404));
        }
        try {
            $head = DocumentHead::of($page);
        } catch (InvalidArgumentException $error) {
            report($error);

            return self::noindex(new JsonResponse(['message' => 'Server Error'], 500));
        }

        return $head === null || $head->noindex() ? self::noindex($response) : $response;
    }

    /**
     * The Inertia page object of the answer; false when the answer is no Inertia page, null when
     * it is one that cannot be read.
     *
     * @return array<array-key, mixed>|false|null
     */
    private static function page(Response $response): array|false|null
    {
        if ($response->headers->get('X-Inertia') === 'true') {
            $page = json_decode((string) $response->getContent(), true);

            return is_array($page) ? $page : null;
        }
        $type = (string) $response->headers->get('Content-Type');
        if (! str_starts_with(strtolower($type), 'text/html')) {
            return false;
        }
        if (preg_match(self::PAGE_SCRIPT, (string) $response->getContent(), $match) !== 1) {
            return false;
        }
        $page = json_decode($match[1], true);

        return is_array($page) ? $page : null;
    }

    private static function noindex(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', DocumentHead::NOINDEX);

        return $response;
    }
}
