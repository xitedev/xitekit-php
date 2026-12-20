<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use InvalidArgumentException;
use Xite\Xitekit\Core\Secret;

/**
 * The answer of an `auth.consent` decision (`auth.schema.json#/$defs/consentResponse`, D241):
 * where the browser goes next, the client's redirect URI with `code` or `error`, `state` and
 * `iss`. Sent only as plain JSON with `Cache-Control: no-store`.
 */
final readonly class ConsentResponse
{
    /** @var Secret<string> the redirect carries the code: it lives outside the object */
    private Secret $redirect;

    private function __construct(#[\SensitiveParameter] string $redirect)
    {
        $this->redirect = new Secret($redirect);
    }

    public static function redirectTo(#[\SensitiveParameter] string $redirect): self
    {
        if (! Mcp::isConsentRedirect($redirect)) {
            throw new InvalidArgumentException("a consent answer's `redirect` is https on a public host name or http on a loopback address, without a fragment or userinfo (D241)");
        }

        return new self($redirect);
    }

    /** @return array{redirect: string} */
    public function toArray(): array
    {
        return ['redirect' => $this->redirect->expose()];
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
