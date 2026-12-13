<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Symfony\Component\HttpFoundation\Response;

/** Answers that serve a file a user uploaded (D74). */
final class Untrusted
{
    /** The CSP of a served upload: the browser runs nothing in it, even HTML or SVG. */
    public const string FILE_CSP = "sandbox; default-src 'none'";

    private function __construct() {}

    /** Marks `$response` as serving an untrusted file: `nosniff` and {@see FILE_CSP}, replacing the page policy. */
    public static function file(Response $response): Response
    {
        $response->headers->set('x-content-type-options', 'nosniff');
        $response->headers->set('content-security-policy', self::FILE_CSP);

        return $response;
    }
}
