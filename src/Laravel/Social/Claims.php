<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Social;

/** The claim checks of an identity token (D215 item 3) and display helpers. */
final class Claims
{
    /** Skew allowed on `exp` and `iat`. */
    public const int SKEW_SECONDS = 5 * 60;

    private function __construct() {}

    /**
     * The failed check of `$claims`, or null: the exact `iss`, `aud` (a string equal to
     * `$clientId`, or an array containing it with `azp` equal to it), `azp` (when present) equal
     * to `$clientId`, `exp` in the future and `iat` not in the future (with the skew), and a
     * non-blank string `sub`.
     *
     * @param  array<array-key, mixed>  $claims
     * @param  list<string>  $issuers
     */
    public static function problem(array $claims, array $issuers, string $clientId, int $now): ?string
    {
        if (! is_string($claims['iss'] ?? null) || ! in_array($claims['iss'], $issuers, true)) {
            return 'iss';
        }
        if ($clientId === '') {
            return 'no client id';
        }
        $aud = $claims['aud'] ?? null;
        $azp = $claims['azp'] ?? null;
        $audOk = $aud === $clientId
            || (is_array($aud) && array_is_list($aud) && in_array($clientId, $aud, true) && $azp === $clientId);
        if (! $audOk) {
            return 'aud';
        }
        if ($azp !== null && $azp !== $clientId) {
            return 'azp';
        }
        if (! is_int($claims['exp'] ?? null) || $now >= $claims['exp'] + self::SKEW_SECONDS) {
            return 'exp';
        }
        if (! is_int($claims['iat'] ?? null) || $now < $claims['iat'] - self::SKEW_SECONDS) {
            return 'iat';
        }
        if (! is_string($claims['sub'] ?? null) || trim($claims['sub']) === '') {
            return 'sub';
        }

        return null;
    }

    /** A masked email for display (`s•••@example.test`). */
    public static function maskEmail(string $email): string
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return "\u{2022}\u{2022}\u{2022}";
        }

        return mb_substr(substr($email, 0, $at), 0, 1)."\u{2022}\u{2022}\u{2022}".substr($email, $at);
    }
}
