<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

/** The claims a confirm token seals: one call of a two-step tool by one principal. */
final readonly class ConfirmClaims
{
    /** Always this kind: no other sealed value passes as a confirm token. */
    public const string KIND = 'xkmcp-confirm';

    /** How long a confirm token holds. */
    public const int TTL_SECONDS = 900;

    public function __construct(
        public string $kind,
        public string $principal,
        public string $tool,
        public string $argsSha256,
        public string $previewSha256,
        public int $expiresAt,
        public string $nonce,
    ) {}

    /** @return array<string, int|string> */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'principal' => $this->principal,
            'tool' => $this->tool,
            'args_sha256' => $this->argsSha256,
            'preview_sha256' => $this->previewSha256,
            'expires_at' => $this->expiresAt,
            'nonce' => $this->nonce,
        ];
    }

    /**
     * The claims of an opened value, or null when it is not shaped like claims.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        foreach (['kind', 'principal', 'tool', 'args_sha256', 'preview_sha256', 'nonce'] as $name) {
            if (! is_string($data[$name] ?? null)) {
                return null;
            }
        }
        if (! is_int($data['expires_at'] ?? null) || count($data) !== 7) {
            return null;
        }

        return new self($data['kind'], $data['principal'], $data['tool'], $data['args_sha256'], $data['preview_sha256'], $data['expires_at'], $data['nonce']);
    }
}
