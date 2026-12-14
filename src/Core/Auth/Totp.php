<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * TOTP (RFC 6238): HMAC-SHA1, 6 digits and a 30-second step by default (D76 item 6), accepting
 * the steps `t-1`, `t` and `t+1`.
 */
final readonly class Totp
{
    public const int PERIOD = 30;

    private function __construct(private string $algorithm, private int $digits) {}

    /** The D76 default: SHA1, 6 digits, 30 seconds. */
    public static function make(): self
    {
        return new self('sha1', 6);
    }

    /** Another HMAC: `sha1`, `sha256` or `sha512` (stated in the URI as `algorithm`). */
    public function algorithm(string $algorithm): self
    {
        if (! in_array($algorithm, ['sha1', 'sha256', 'sha512'], true)) {
            throw new InvalidArgumentException('Totp: the algorithm is sha1, sha256 or sha512');
        }

        return new self($algorithm, $this->digits);
    }

    /** 8 digits instead of 6. */
    public function eightDigits(): self
    {
        return new self($this->algorithm, 8);
    }

    /** The step of a Unix time in seconds. */
    public static function stepAt(int $unixSeconds): int
    {
        return $unixSeconds < 0 ? 0 : intdiv($unixSeconds, self::PERIOD);
    }

    /** The code of `$step` (RFC 4226 dynamic truncation), zero-padded. */
    public function code(TotpSecret $secret, int $step): string
    {
        $digest = hash_hmac($this->algorithm, pack('J', $step), $secret->bytes(), true);
        $offset = ord($digest[strlen($digest) - 1]) & 0x0F;
        $binary = ((ord($digest[$offset]) & 0x7F) << 24)
            | (ord($digest[$offset + 1]) << 16)
            | (ord($digest[$offset + 2]) << 8)
            | ord($digest[$offset + 3]);

        return str_pad((string) ($binary % (10 ** $this->digits)), $this->digits, '0', STR_PAD_LEFT);
    }

    /**
     * The step `$input` matches at `$unixSeconds` (`t-1`, `t` or `t+1`), or null. White space
     * is removed first; anything but the right number of ASCII digits never matches. Every
     * candidate is compared in constant time. The caller records the step and refuses a step at
     * or before the last accepted one (no replay).
     */
    public function verify(TotpSecret $secret, #[SensitiveParameter] string $input, int $unixSeconds): ?int
    {
        $input = (string) preg_replace('/\s+/u', '', $input);
        if (strlen($input) !== $this->digits || preg_match('/^[0-9]+$/D', $input) !== 1) {
            return null;
        }
        $now = self::stepAt($unixSeconds);
        $found = null;
        foreach ([max(0, $now - 1), $now, $now + 1] as $step) {
            if (hash_equals($this->code($secret, $step), $input) && $found === null) {
                $found = $step;
            }
        }

        return $found;
    }

    /** The `otpauth://totp/` key URI of D76; the renderer draws the QR code from it locally. */
    public function otpauthUri(TotpSecret $secret, string $issuer, string $account): string
    {
        // RFC 3986 unreserved characters only, unlike `encodeURIComponent`.
        $issuer = rawurlencode($issuer);

        return sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=%s&digits=%d&period=%d',
            $issuer,
            rawurlencode($account),
            $secret->base32(),
            $issuer,
            strtoupper($this->algorithm),
            $this->digits,
            self::PERIOD,
        );
    }
}
