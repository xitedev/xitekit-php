<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use InvalidArgumentException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;

/** The links a mail carries (D158): a sign-up's or a password reset's link page. */
final class AccountLinks
{
    private function __construct() {}

    /**
     * The absolute URL of `$local` (a same-origin `localHref`) for a mail: the configured
     * `app.url`, never the request's host, which a forged `Host` or `X-Forwarded-Host` would
     * point at another site.
     *
     * @throws InvalidArgumentException when `$local` is not a `localHref` or `app.url` no origin
     */
    public static function mailLink(#[SensitiveParameter] string $local): string
    {
        Check::localHref($local);
        $root = config('app.url');
        if (! is_string($root) || preg_match('#^https?://[^/?\#]+$#D', rtrim($root, '/')) !== 1) {
            throw new InvalidArgumentException('AccountLinks::mailLink: app.url is no origin');
        }

        return rtrim($root, '/').$local;
    }

    /**
     * The link page of `$token` for `$email` under `$page`: `{page}/{token}?email={email}`.
     *
     * @throws InvalidArgumentException for an empty, `.` or `..` token
     */
    public static function page(string $page, #[SensitiveParameter] string $token, string $email): string
    {
        Check::localHref($page);
        $segment = Href::pathSegment($token);
        if ($segment === null) {
            throw new InvalidArgumentException('AccountLinks::page: a token is one path segment');
        }

        return rtrim($page, '/').'/'.$segment.'?email='.Href::encodeUriComponent($email);
    }

    /**
     * The answer of a page opened from a mailed link (D158): its URL carries a grant and its form
     * a token, so it is exactly `Cache-Control: no-store` and `Referrer-Policy: no-referrer`.
     */
    public static function linkPage(Response $response): Response
    {
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return ExactHeaderBag::cacheControl($response, 'no-store');
    }
}
