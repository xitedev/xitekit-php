<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use InvalidArgumentException;

/**
 * The answer of an `auth.consent` decision (`auth.schema.json#/$defs/consentResponse`, D241):
 * where the browser goes next, the client's redirect URI with `code` or `error`, `state` and
 * `iss`. Sent only as plain JSON with `Cache-Control: no-store`.
 */
final readonly class ConsentResponse
{
    private function __construct(private string $redirect) {}

    public static function redirectTo(string $redirect): self
    {
        if (! Mcp::isConsentRedirect($redirect)) {
            throw new InvalidArgumentException("a consent answer's `redirect` is https on a public host name or http on a loopback address, without a fragment or userinfo (D241)");
        }

        return new self($redirect);
    }

    /** @return array{redirect: string} */
    public function toArray(): array
    {
        return ['redirect' => $this->redirect];
    }

    /** It carries an authorization code: never stored in a session, cache or queue payload. */
    public function __serialize(): array
    {
        throw new \LogicException('a consent answer is sent once and never serialized');
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['redirect' => '[redacted]'];
    }
}
