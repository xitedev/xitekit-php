<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use SensitiveParameter;

/**
 * A TOTP secret (D76 item 6): at least 160 bits from a CSPRNG. It never prints, serializes or
 * dumps; store {@see self::base32()} encrypted and read it back with {@see self::fromBase32()}.
 */
final class TotpSecret
{
    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private function __construct(#[SensitiveParameter] private readonly string $bytes) {}

    /** A fresh 20-byte (160-bit) secret. */
    public static function generate(): self
    {
        return new self(random_bytes(20));
    }

    /** A secret stored with {@see self::base32()}; null unless whole base32 of 160 bits or more. */
    public static function fromBase32(#[SensitiveParameter] string $text): ?self
    {
        $bytes = self::decode($text);

        return $bytes !== null && strlen($bytes) >= 20 ? new self($bytes) : null;
    }

    /**
     * Any whole, non-empty base32 secret: a runner reads a server's secret as it is (D155).
     *
     * @internal
     */
    public static function anyLength(#[SensitiveParameter] string $text): ?self
    {
        $bytes = self::decode($text);

        return $bytes !== null && $bytes !== '' ? new self($bytes) : null;
    }

    /** RFC 4648 base32, uppercase, without padding: the `setup.secret` of D76. It is the secret itself. */
    public function base32(): string
    {
        $out = '';
        $buffer = 0;
        $bits = 0;
        foreach (str_split($this->bytes) as $byte) {
            $buffer = (($buffer << 8) | ord($byte)) & 0xFFFF;
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $out .= self::ALPHABET[($buffer >> $bits) & 31];
            }
        }
        if ($bits > 0) {
            $out .= self::ALPHABET[($buffer << (5 - $bits)) & 31];
        }

        return $out;
    }

    /** @internal raw key bytes, for test vectors */
    public static function fromBytes(#[SensitiveParameter] string $bytes): self
    {
        return new self($bytes);
    }

    /** @internal the raw key of the HMAC */
    public function bytes(): string
    {
        return $this->bytes;
    }

    private static function decode(string $text): ?string
    {
        if (! in_array(strlen($text) % 8, [0, 2, 4, 5, 7], true)) {
            return null;
        }
        $out = '';
        $buffer = 0;
        $bits = 0;
        foreach ($text === '' ? [] : str_split($text) as $char) {
            $value = strpos(self::ALPHABET, $char);
            if ($value === false) {
                return null;
            }
            $buffer = (($buffer << 5) | $value) & 0xFFFF;
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buffer >> $bits) & 0xFF);
            }
        }
        // The leftover bits of a canonical encoding are zero.
        if (($buffer & ((1 << $bits) - 1)) !== 0) {
            return null;
        }

        return $out;
    }

    public function __debugInfo(): array
    {
        return ['secret' => '[redacted]'];
    }

    /** @return array<never> */
    public function __serialize(): array
    {
        throw new \LogicException('A TOTP secret is never serialized');
    }
}
