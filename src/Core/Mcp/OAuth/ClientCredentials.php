<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

use Xite\Xitekit\Core\Secret;

/**
 * How a client identified itself at the token or revocation endpoint (RFC 6749 §2.3.1). The
 * secret lives in a {@see Secret}; `$basic` says it came in an `Authorization: Basic` header
 * (a failure then answers `401` with `WWW-Authenticate: Basic`).
 */
final readonly class ClientCredentials
{
    public const int MAX_SECRET_BYTES = 256;

    /** @param Secret<string>|null $secret */
    public function __construct(public ?string $clientId, public ?Secret $secret, public bool $basic) {}

    /**
     * The credentials from the header and the form body: one method only; a `client_id` in
     * both places must agree.
     *
     * @throws OAuthError `invalid_request` for a repeated parameter or secrets in both places;
     *                    `invalid_client` for a malformed Basic header or differing client ids
     */
    public static function read(#[\SensitiveParameter] ?string $authorization, Params $params): self
    {
        $bodyId = $params->one('client_id');
        $bodySecret = $params->one('client_secret');
        if ($bodySecret !== null && strlen($bodySecret) > self::MAX_SECRET_BYTES) {
            throw OAuthError::invalidClient('client authentication failed');
        }
        if ($authorization === null) {
            return new self($bodyId, $bodySecret === null ? null : new Secret($bodySecret), false);
        }
        $malformed = static fn (): OAuthError => OAuthError::invalidClient('malformed client authentication');
        $parts = explode(' ', trim($authorization), 2);
        if (count($parts) !== 2 || strcasecmp($parts[0], 'basic') !== 0) {
            throw $malformed();
        }
        if ($bodySecret !== null) {
            throw OAuthError::invalidRequest('use one client authentication method');
        }
        // Strict base64 with padding, as the reference decoder: one spelling per credential.
        $encoded = trim($parts[1]);
        if (strlen($encoded) % 4 !== 0 || preg_match('/^[A-Za-z0-9+\/]*={0,2}$/D', $encoded) !== 1) {
            throw $malformed();
        }
        $text = base64_decode($encoded, true);
        if ($text === false || ! mb_check_encoding($text, 'UTF-8') || ! str_contains($text, ':')) {
            throw $malformed();
        }
        [$id, $secret] = explode(':', $text, 2);
        $id = self::part($id, Authorize::MAX_CLIENT_ID_BYTES) ?? throw $malformed();
        $secret = self::part($secret, self::MAX_SECRET_BYTES) ?? throw $malformed();
        if ($bodyId !== null && $bodyId !== $id) {
            throw OAuthError::invalidClient('client ids differ');
        }

        return new self($id, new Secret($secret), true);
    }

    private static function part(#[\SensitiveParameter] string $part, int $max): ?string
    {
        $decoded = Params::decode($part);

        return $decoded !== null && $decoded !== '' && strlen($decoded) <= $max && preg_match('/\p{Cc}/u', $decoded) !== 1 ? $decoded : null;
    }
}
