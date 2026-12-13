<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * A header bag that can send a `Cache-Control` exactly as written. Symfony adds `private` to a
 * `Cache-Control` without `public` or `private`, so `no-store` would go out as
 * `no-store, private`; the spec pins exactly `no-store` on many answers (D131, D160, D163).
 */
final class ExactHeaderBag extends ResponseHeaderBag
{
    private ?string $exact = null;

    /** Sends `$value` as the `Cache-Control` of `$response`, exactly. */
    public static function cacheControl(Response $response, string $value): Response
    {
        if (preg_match('/^[\x20-\x7E]+$/D', $value) !== 1) {
            throw new \InvalidArgumentException('Cache-Control must be visible ASCII');
        }
        $bag = $response->headers;
        if (! $bag instanceof self) {
            $bag = new self($response->headers->allPreserveCaseWithoutCookies());
            foreach ($response->headers->getCookies() as $cookie) {
                $bag->setCookie($cookie);
            }
            $response->headers = $bag;
        }
        $bag->exact = $value;
        $bag->set('Cache-Control', $value);

        return $response;
    }

    public function set(string $key, string|array|null $values, bool $replace = true): void
    {
        if (strtolower($key) === 'cache-control' && (! $replace || $values !== $this->exact)) {
            $this->exact = null;
        }
        parent::set($key, $values, $replace);
    }

    public function remove(string $key): void
    {
        if (strtolower($key) === 'cache-control') {
            $this->exact = null;
        }
        parent::remove($key);
    }

    protected function computeCacheControlValue(): string
    {
        return $this->exact ?? parent::computeCacheControlValue();
    }
}
