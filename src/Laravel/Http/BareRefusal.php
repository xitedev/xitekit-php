<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http;

use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A bare refusal (D130, D157): the status alone, with no body, no `Content-Type` (Symfony
 * would add `text/html` when preparing it) and `Cache-Control` exactly `no-store`, so the
 * answer tells nothing beyond its status and is never stored.
 */
final class BareRefusal extends Response
{
    /** @throws InvalidArgumentException for a status that is no client error */
    public function __construct(int $status)
    {
        if ($status < 400 || $status > 499) {
            throw new InvalidArgumentException("a refusal is a 4xx status, not {$status}");
        }
        parent::__construct('', $status);
        ExactHeaderBag::cacheControl($this, 'no-store');
    }

    public function prepare(Request $request): static
    {
        parent::prepare($request);
        $this->headers->remove('Content-Type');

        return $this;
    }

    /**
     * Under php-fpm or mod_php, PHP itself sends `Content-Type: text/html` from
     * `default_mimetype` for an answer without one; a bare refusal has no type.
     */
    public function sendHeaders(?int $statusCode = null): static
    {
        ini_set('default_mimetype', '');

        return parent::sendHeaders($statusCode);
    }

    public function setContent(?string $content): static
    {
        if ($content !== null && $content !== '') {
            throw new InvalidArgumentException('a bare refusal has no body');
        }

        return parent::setContent($content);
    }
}
