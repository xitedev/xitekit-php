<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

use RuntimeException;

/**
 * An OAuth error with a fixed, non-sensitive description: always a literal, never a value the
 * client sent, since it goes into redirects, JSON answers and the exception message.
 */
final class OAuthError extends RuntimeException
{
    public function __construct(public readonly OAuthErrorCode $error, public readonly string $description)
    {
        parent::__construct("{$error->value}: {$description}");
    }

    public static function invalidRequest(string $description): self
    {
        return new self(OAuthErrorCode::InvalidRequest, $description);
    }

    public static function invalidGrant(string $description): self
    {
        return new self(OAuthErrorCode::InvalidGrant, $description);
    }

    public static function invalidClient(string $description): self
    {
        return new self(OAuthErrorCode::InvalidClient, $description);
    }

    /**
     * The HTTP status of a token or revocation answer: `401` for `invalid_client`, `500` for
     * `server_error`, `503` for `temporarily_unavailable`, else `400`.
     */
    public function status(): int
    {
        return match ($this->error) {
            OAuthErrorCode::InvalidClient => 401,
            OAuthErrorCode::ServerError => 500,
            OAuthErrorCode::TemporarilyUnavailable => 503,
            default => 400,
        };
    }

    /** @return array{error: string, error_description: string} */
    public function body(): array
    {
        return ['error' => $this->error->value, 'error_description' => $this->description];
    }
}
