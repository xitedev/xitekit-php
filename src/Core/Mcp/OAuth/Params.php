<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

use Xite\Xitekit\Core\Secret;

/**
 * `application/x-www-form-urlencoded` parameters (a query string without `?`, or a form
 * body), decoded strictly and kept in order with repeats, so a repeated parameter is refused
 * (RFC 6749 §3.1) rather than one copy silently winning, as PHP's own parsing does. The pairs
 * carry client secrets, codes and tokens, so they live in a {@see Secret}: no dump, export or
 * serialization of a `Params` shows them.
 */
final readonly class Params
{
    /** The most bytes a query string or form body may carry. */
    public const int MAX_BYTES = 8192;

    /** @var Secret<list<array{0: string, 1: string}>> */
    private Secret $pairs;

    /** @param list<array{0: string, 1: string}> $pairs */
    private function __construct(#[\SensitiveParameter] array $pairs)
    {
        $this->pairs = new Secret($pairs);
    }

    /** @throws OAuthError `invalid_request` for text over 8 KiB or a malformed parameter */
    public static function parse(#[\SensitiveParameter] string $raw): self
    {
        if (strlen($raw) > self::MAX_BYTES) {
            throw OAuthError::invalidRequest('request too large');
        }
        $pairs = [];
        foreach (explode('&', $raw) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$name, $value] = str_contains($pair, '=') ? explode('=', $pair, 2) : [$pair, ''];
            $name = self::decode($name);
            $value = self::decode($value);
            if ($name === null || $value === null) {
                throw OAuthError::invalidRequest('malformed parameter');
            }
            $pairs[] = [$name, $value];
        }

        return new self($pairs);
    }

    /**
     * One component decoded: `+` is a space, every `%` starts two hex digits, the result is
     * UTF-8 without NUL; null otherwise.
     */
    public static function decode(#[\SensitiveParameter] string $component): ?string
    {
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $component) === 1) {
            return null;
        }
        $decoded = rawurldecode(str_replace('+', ' ', $component));

        return mb_check_encoding($decoded, 'UTF-8') && ! str_contains($decoded, "\0") ? $decoded : null;
    }

    /**
     * The value of `$name`; null when absent or empty.
     *
     * @throws OAuthError `invalid_request` when `$name` appears more than once, even empty
     */
    public function one(string $name): ?string
    {
        $found = null;
        $seen = false;
        foreach ($this->pairs->expose() as [$key, $value]) {
            if ($key !== $name) {
                continue;
            }
            if ($seen) {
                throw OAuthError::invalidRequest('a parameter is repeated');
            }
            $seen = true;
            $found = $value;
        }

        return $found === '' ? null : $found;
    }

    /** Whether `$name` is present at all, even empty. */
    public function has(string $name): bool
    {
        foreach ($this->pairs->expose() as [$key]) {
            if ($key === $name) {
                return true;
            }
        }

        return false;
    }
}
