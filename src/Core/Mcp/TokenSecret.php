<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

use Xite\Xitekit\Core\Auth\Mcp;
use Xite\Xitekit\Core\Secret;

/**
 * A token secret (D243 item 3): 256 bits from the CSPRNG, base64url, prefixed for secret
 * scanners, stored only as SHA-256. The text lives in a {@see Secret}, outside the object, so
 * no dump, export or `(array)` cast shows it; it refuses `serialize()` and cloning; the secret leaves only through {@see expose()}, once, in the answer
 * that created or rotated it.
 */
final class TokenSecret
{
    /** Random bytes in a secret. */
    public const int BYTES = 32;

    /** @var Secret<string> */
    private readonly Secret $text;

    private function __construct(public readonly TokenKind $kind, #[\SensitiveParameter] string $text)
    {
        $this->text = new Secret($text);
    }

    public static function generate(TokenKind $kind): self
    {
        return new self($kind, $kind->prefix().self::randomText());
    }

    /** The whole secret. Show it once; never log it, store it or put it in a URL. */
    public function expose(): string
    {
        return $this->text->expose();
    }

    /** The prefix and the first 4 characters of the random part: what a token list shows. */
    public function shownPrefix(): string
    {
        return substr($this->text->expose(), 0, strlen($this->kind->prefix()) + Mcp::MAX_PREFIX_SECRET_CHARS);
    }

    /** The SHA-256 the store keeps, as lowercase hex. */
    public function hash(): string
    {
        return self::hashOf($this->text->expose());
    }

    /**
     * 32 random bytes as 43 base64url characters without a prefix: an authorization code, a
     * pending consent request id or a client secret. Store only its hash.
     */
    public static function randomText(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::BYTES)), '+/', '-_'), '=');
    }

    /** The SHA-256 of a presented secret, as lowercase hex: never compare secrets as text. */
    public static function hashOf(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** Whether `$secret` is `$kind`'s prefix and 43 base64url characters; refuse others unlooked. */
    public static function isShaped(#[\SensitiveParameter] string $secret, TokenKind $kind): bool
    {
        return str_starts_with($secret, $kind->prefix())
            && preg_match('/^[A-Za-z0-9_-]{43}$/D', substr($secret, strlen($kind->prefix()))) === 1;
    }

    public function __clone()
    {
        throw new \LogicException('a token secret is not cloned');
    }

    public function __serialize(): array
    {
        throw new \LogicException('a token secret is shown once and never serialized');
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['secret' => $this->shownPrefix().'…'];
    }
}
