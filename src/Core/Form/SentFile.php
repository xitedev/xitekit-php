<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Secret;

/**
 * One file item of a save (D69): a kept media id of the field's `existing`, or a new upload by
 * its token, with the error key of the item (`photo`, `gallery.2`). The token is redacted from
 * dumps.
 */
final readonly class SentFile
{
    /** @param Secret<string>|null $token */
    private function __construct(public string $key, public ?Key $kept, private ?Secret $token) {}

    public static function kept(string $key, Key $id): self
    {
        return new self($key, $id, null);
    }

    public static function upload(string $key, #[\SensitiveParameter] string $token): self
    {
        return new self($key, null, new Secret($token));
    }

    public function isNew(): bool
    {
        return $this->token !== null;
    }

    /**
     * The sent token, as is: it may be empty or break the token rule. Check it against the token
     * store with no early exit, so every unusable token answers alike (D69 item 8, D128).
     */
    public function token(): ?string
    {
        return $this->token?->expose();
    }

    /** @return array{key: string, kept: Key|null, token: string|null} */
    public function __debugInfo(): array
    {
        return ['key' => $this->key, 'kept' => $this->kept, 'token' => $this->token === null ? null : '<redacted>'];
    }
}
