<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Secret;

/** The token endpoint's answer, sent with `Cache-Control: no-store`; the tokens live in a {@see Secret}. */
final readonly class TokenResponse implements \JsonSerializable
{
    /** @var Secret<array{access_token: string, token_type: string, expires_in: int, refresh_token: string, scope: string}> */
    private Secret $wire;

    public function __construct(#[\SensitiveParameter] string $accessToken, #[\SensitiveParameter] string $refreshToken, int $expiresIn, McpLevel $level)
    {
        $this->wire = new Secret([
            'access_token' => $accessToken,
            'token_type' => 'Bearer',
            'expires_in' => $expiresIn,
            'refresh_token' => $refreshToken,
            'scope' => $level->scope(),
        ]);
    }

    /** @return array{access_token: string, token_type: string, expires_in: int, refresh_token: string, scope: string} */
    public function toArray(): array
    {
        return $this->wire->expose();
    }

    public function jsonSerialize(): never
    {
        throw new \LogicException('send toArray() once: a token answer is never encoded implicitly');
    }

    public function __serialize(): never
    {
        throw new \LogicException('a token answer is sent once and never serialized');
    }
}
