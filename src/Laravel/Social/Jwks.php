<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Social;

use OpenSSLAsymmetricKey;

/**
 * Compact JWS verification against a JWK set, RS256 (2048 to 8192 bit keys) or ES256 (P-256)
 * only. A header with `crit` is refused; `jku`, `x5u` and `jwk` are never read.
 *
 * @internal
 */
final class Jwks
{
    /** No key of the set matches the token's `kid` and algorithm. */
    public const string UNKNOWN_KEY = 'unknown key';

    private function __construct() {}

    /**
     * The verified payload of `$token` signed by a key of `$keys`, or the problem as a string
     * ({@see self::UNKNOWN_KEY} when no key fits).
     *
     * @param  array<array-key, mixed>  $keys  a JWK set
     * @return array<array-key, mixed>|string
     */
    public static function verify(string $token, array $keys): array|string
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return 'token shape';
        }
        [$head, $body, $sig] = $parts;
        $header = self::json($head);
        if ($header === null) {
            return 'token header';
        }
        if (array_key_exists('crit', $header)) {
            return 'crit';
        }
        $alg = $header['alg'] ?? null;
        if ($alg !== 'RS256' && $alg !== 'ES256') {
            return 'alg';
        }
        $signature = self::decode($sig);
        if ($signature === null) {
            return 'signature encoding';
        }
        $kid = $header['kid'] ?? null;
        if ($kid !== null && ! is_string($kid)) {
            return 'kid';
        }
        $candidates = [];
        foreach (is_array($keys['keys'] ?? null) ? $keys['keys'] : [] as $key) {
            if (is_array($key) && self::fits($key, $alg) && ($kid === null || ($key['kid'] ?? null) === $kid)) {
                $candidates[] = $key;
            }
        }
        if ($candidates === []) {
            return self::UNKNOWN_KEY;
        }
        if (count($candidates) > 1) {
            return $kid !== null ? 'duplicate kid' : self::UNKNOWN_KEY;
        }
        $public = $alg === 'RS256' ? self::rsaKey($candidates[0]) : self::ecKey($candidates[0]);
        if ($public === null) {
            return 'key';
        }
        if ($alg === 'ES256') {
            if (strlen($signature) !== 64) {
                return 'signature';
            }
            $signature = self::sequence(self::integer(substr($signature, 0, 32)).self::integer(substr($signature, 32)));
        }
        if (openssl_verify("{$head}.{$body}", $signature, $public, OPENSSL_ALGO_SHA256) !== 1) {
            return 'signature';
        }
        $claims = self::json($body);

        return $claims ?? 'token payload';
    }

    /** @param  array<array-key, mixed>  $key */
    private static function fits(array $key, string $alg): bool
    {
        $typed = $alg === 'RS256'
            ? ($key['kty'] ?? null) === 'RSA'
            : ($key['kty'] ?? null) === 'EC' && ($key['crv'] ?? null) === 'P-256';
        $ops = $key['key_ops'] ?? null;
        $verifies = $ops === null || (is_array($ops) && in_array('verify', $ops, true));

        return $typed && $verifies
            && (! array_key_exists('alg', $key) || $key['alg'] === $alg)
            && (! array_key_exists('use', $key) || $key['use'] === 'sig');
    }

    /** @param  array<array-key, mixed>  $key */
    private static function rsaKey(array $key): ?OpenSSLAsymmetricKey
    {
        $n = is_string($key['n'] ?? null) ? self::decode($key['n']) : null;
        $e = is_string($key['e'] ?? null) ? self::decode($key['e']) : null;
        if ($n === null || $e === null || $e === '') {
            return null;
        }
        $exponent = ltrim($e, "\0");
        // An odd exponent of 3 or more (as ring requires): e = 1 or an even e makes signatures forgeable.
        if ($exponent === '' || strlen($exponent) > 4 || (ord($exponent[strlen($exponent) - 1]) & 1) === 0 || (strlen($exponent) === 1 && ord($exponent) < 3)) {
            return null;
        }
        $bits = strlen(ltrim($n, "\0")) * 8;
        if ($bits < 2048 || $bits > 8192) {
            return null;
        }
        $rsa = self::sequence(self::integer($n).self::integer($e));
        // SubjectPublicKeyInfo: rsaEncryption, NULL parameters.
        $info = self::sequence(hex2bin('300d06092a864886f70d0101010500').self::bitString($rsa));

        return self::pem($info);
    }

    /** @param  array<array-key, mixed>  $key */
    private static function ecKey(array $key): ?OpenSSLAsymmetricKey
    {
        $x = is_string($key['x'] ?? null) ? self::decode($key['x']) : null;
        $y = is_string($key['y'] ?? null) ? self::decode($key['y']) : null;
        if ($x === null || $y === null || strlen($x) !== 32 || strlen($y) !== 32) {
            return null;
        }
        // SubjectPublicKeyInfo: id-ecPublicKey, prime256v1, an uncompressed point.
        $info = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200')."\x04".$x.$y;

        return self::pem($info);
    }

    private static function pem(string $der): ?OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n");

        return $key === false ? null : $key;
    }

    private static function integer(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || ord($bytes[0]) > 0x7F) {
            $bytes = "\0".$bytes;
        }

        return "\x02".self::length(strlen($bytes)).$bytes;
    }

    private static function sequence(string $content): string
    {
        return "\x30".self::length(strlen($content)).$content;
    }

    private static function bitString(string $content): string
    {
        return "\x03".self::length(strlen($content) + 1)."\0".$content;
    }

    private static function length(int $length): string
    {
        if ($length < 0x80) {
            return pack('C', $length);
        }
        $bytes = ltrim(pack('N', $length), "\0");

        return pack('C', 0x80 | strlen($bytes)).$bytes;
    }

    private static function decode(string $part): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]*$/D', $part) !== 1) {
            return null;
        }
        $bytes = base64_decode(strtr($part, '-_', '+/'), true);
        // Canonical only: unused trailing bits must be zero, as base64url without padding requires.
        if ($bytes === false || rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=') !== $part) {
            return null;
        }

        return $bytes;
    }

    /** @return array<array-key, mixed>|null */
    private static function json(string $part): ?array
    {
        $bytes = self::decode($part);
        if ($bytes === null) {
            return null;
        }
        $value = json_decode($bytes, true, 32);

        return is_array($value) && ! array_is_list($value) ? $value : null;
    }
}
