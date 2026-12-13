<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The bytes of a stored file with `Content-Type` exactly as stored: Symfony would add
 * `; charset=UTF-8` to a `text/*` type when preparing the answer (D130 item 2).
 */
final class MediaFile extends Response
{
    public function __construct(string $bytes, int $status, private readonly string $mime)
    {
        parent::__construct($bytes, $status, ['Content-Type' => $mime]);
    }

    public function prepare(Request $request): static
    {
        parent::prepare($request);
        $this->headers->set('Content-Type', $this->mime);
        // Symfony drops `Cache-Control` from an attachment for a client claiming old IE over HTTPS.
        ExactHeaderBag::cacheControl($this, 'no-store');

        return $this;
    }

    /**
     * Under php-fpm or mod_php, PHP itself adds `;charset=UTF-8` to a `text/*` type from
     * `default_charset` when the header is set; this request sends no page after the file.
     */
    public function sendHeaders(?int $statusCode = null): static
    {
        ini_set('default_charset', '');

        return parent::sendHeaders($statusCode);
    }
}
