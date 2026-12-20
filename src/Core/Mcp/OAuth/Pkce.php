<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

/** PKCE with `S256` only (RFC 7636). */
final class Pkce
{
    private function __construct() {}

    /** A code challenge or verifier: 43 to 128 unreserved characters. */
    public static function isWellFormed(#[\SensitiveParameter] string $value): bool
    {
        return preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $value) === 1;
    }

    /** An `S256` challenge: exactly 43 base64url characters. */
    public static function isWellFormedChallenge(string $value): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}$/D', $value) === 1;
    }

    /** The `S256` challenge of `$verifier`: base64url without padding of its SHA-256. */
    public static function challengeOf(#[\SensitiveParameter] string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /** Whether `$verifier` is well formed and its challenge is `$challenge`, in constant time. */
    public static function verify(#[\SensitiveParameter] string $verifier, string $challenge): bool
    {
        return self::isWellFormed($verifier)
            && self::isWellFormedChallenge($challenge)
            && hash_equals($challenge, self::challengeOf($verifier));
    }
}
