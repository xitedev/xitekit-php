<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use InvalidArgumentException;
use Xite\Xitekit\Core\Validate;

/**
 * An edit lock the client echoes on save (`common.schema.json#/$defs/lockedState`): an opaque
 * token of 16 to 1024 characters of `[A-Za-z0-9._~-]`, bound to the record and the session by
 * the server.
 */
final readonly class LockedState
{
    private function __construct(public string $token, public ?string $expiresAt) {}

    public static function of(string $token, ?string $expiresAt = null): self
    {
        if (preg_match('/^[A-Za-z0-9._~-]{16,1024}$/D', $token) !== 1) {
            throw new InvalidArgumentException('a lock token is 16 to 1024 characters of [A-Za-z0-9._~-]');
        }
        if ($expiresAt !== null && ! Validate::instant($expiresAt)) {
            throw new InvalidArgumentException('a lock `expiresAt` is a UTC instant YYYY-MM-DDTHH:MM:SSZ');
        }

        return new self($token, $expiresAt);
    }

    /** @return array{token: string, expiresAt?: string} */
    public function toArray(): array
    {
        return $this->expiresAt === null ? ['token' => $this->token] : ['token' => $this->token, 'expiresAt' => $this->expiresAt];
    }
}
