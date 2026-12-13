<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use InvalidArgumentException;

/**
 * The answer of a `profile.twofactor` action (D76), sent only as plain JSON with
 * `Cache-Control: no-store`: never in props, a flash, a toast, a log or an error body. `setup`
 * answers `enable` (secret and key URI shown once), `recoveryCodes` answers `confirm` and
 * `recovery-codes` (the whole new set, shown once; keep only hashes), `status: disabled`
 * answers `disable`. `print_r`/`var_dump` never show the secret or the codes and the answer
 * refuses `serialize()`; `var_export()` is not covered, so never export it.
 */
final class TwoFactorResponse
{
    /** @param array<string, mixed> $wire */
    private function __construct(private readonly array $wire) {}

    /**
     * The pending enrollment: the unpadded base32 secret (32 to 128 characters) and its
     * `otpauth://totp/` key URI, whose only parameters are `secret` (equal to `$secret`),
     * `issuer`, `algorithm` (SHA1, SHA256, SHA512), `digits` (6, 8) and `period` (30).
     */
    public static function setup(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $otpauthUri): self
    {
        $problem = self::setupProblem($secret, $otpauthUri);
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }

        return new self(['setup' => ['secret' => $secret, 'otpauthUri' => $otpauthUri]]);
    }

    /** @param list<string> $codes */
    public static function recoveryCodes(#[\SensitiveParameter] array $codes): self
    {
        $problem = RecoveryCodes::problem($codes);
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }

        return new self(['recoveryCodes' => $codes]);
    }

    public static function disabled(): self
    {
        return new self(['status' => 'disabled']);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->wire;
    }

    /** Never stored in a session, cache or queue payload: send it and drop it. */
    public function __serialize(): array
    {
        throw new \LogicException('a two-factor answer is shown once and never serialized');
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['answer' => (string) array_key_first($this->wire).' [redacted]'];
    }

    /** Why a setup breaks D76, if it does (never quoting the secret). */
    public static function setupProblem(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $otpauthUri): ?string
    {
        if (preg_match('/^[A-Z2-7]{32,128}$/D', $secret) !== 1) {
            return '`setup.secret` is not 32 to 128 base32 characters (D76)';
        }
        if (! in_array(strlen($secret) % 8, [0, 2, 4, 5, 7], true)) {
            return '`setup.secret` is not a whole unpadded base32 key (D76)';
        }
        if (strlen($otpauthUri) > 2048 || preg_match('~^otpauth://totp/[^\s\x{FEFF}?#/]+\?([^\s\x{FEFF}#]*)$~Du', $otpauthUri, $match) !== 1) {
            return '`setup.otpauthUri` does not match the key URI pattern (D76)';
        }
        $allowed = ['secret' => null, 'issuer' => null, 'algorithm' => '/^(SHA1|SHA256|SHA512)$/D', 'digits' => '/^(6|8)$/D', 'period' => '/^30$/D'];
        $seen = [];
        foreach (explode('&', $match[1]) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$name, $value] = str_contains($pair, '=') ? explode('=', $pair, 2) : [$pair, ''];
            $name = self::decode($name);
            $value = self::decode($value);
            if ($name === null || $value === null) {
                return '`setup.otpauthUri` has invalid percent-encoding (D76)';
            }
            $name = mb_strtolower($name, 'UTF-8');
            if (! array_key_exists($name, $allowed)) {
                return '`setup.otpauthUri` has a parameter that is not allowed (D76)';
            }
            if ($allowed[$name] !== null && preg_match($allowed[$name], $value) !== 1) {
                return "`setup.otpauthUri` has a `{$name}` value that is not allowed (D76)";
            }
            if (array_key_exists($name, $seen)) {
                return "`setup.otpauthUri` repeats the parameter `{$name}` (D76)";
            }
            $seen[$name] = $value;
        }
        if (($seen['secret'] ?? null) !== $secret) {
            return '`setup.otpauthUri` secret differs from `setup.secret` (D76)';
        }

        return null;
    }

    private static function decode(string $text): ?string
    {
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $text) === 1) {
            return null;
        }
        $decoded = rawurldecode($text);

        return mb_check_encoding($decoded, 'UTF-8') ? $decoded : null;
    }
}
