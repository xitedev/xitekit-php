<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Xite\Xitekit\Core\Auth\McpLevel;

/** A security event an actor is told about: never a token, code or redirect URI. */
final readonly class McpEvent
{
    public function __construct(
        public McpEventKind $kind,
        /** The token's or the client's name. */
        public string $subject,
        /** The level created, reached or raised to. */
        public ?McpLevel $level = null,
        /** Why a connection ended. */
        public ?string $reason = null,
    ) {}

    /** @return array{kind: string, subject: string, level: ?string, reason: ?string} */
    public function toArray(): array
    {
        return ['kind' => $this->kind->value, 'subject' => $this->subject, 'level' => $this->level?->value, 'reason' => $this->reason];
    }
}
