<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Xite\Xitekit\Core\Auth\McpLevel;

/** An OAuth grant: one connected app of one actor, at one level, until it ends. */
final readonly class Grant
{
    public function __construct(
        public int $id,
        public Owner $owner,
        public int $clientRef,
        public McpLevel $level,
        public string $resource,
        public int $createdAt,
        public ?int $activatedAt,
        public int $expiresAt,
        public ?int $revokedAt,
        public ?string $revokedReason,
        public ?int $lastUsedAt,
        public ?string $redirectUri,
    ) {}

    /** The row as the grant table stores it; null for a row that reaches nothing (an unknown level or owner). */
    public static function fromRow(object $row): ?self
    {
        $level = McpLevel::tryFrom(is_string($row->level ?? null) ? $row->level : '');
        $owner = Owner::fromParts(is_string($row->user_type ?? null) ? $row->user_type : '', self::text($row->user_id ?? null));
        $id = McpClient::number($row->id ?? null);
        $client = McpClient::number($row->client_ref ?? null);
        $created = McpClient::number($row->created_at ?? null);
        $expires = McpClient::number($row->expires_at ?? null);
        if ($level === null || $owner === null || $id === null || $client === null || $created === null || $expires === null) {
            return null;
        }

        return new self(
            $id, $owner, $client, $level, self::text($row->resource ?? null), $created,
            McpClient::number($row->activated_at ?? null), $expires, McpClient::number($row->revoked_at ?? null),
            is_string($row->revoked_reason ?? null) ? $row->revoked_reason : null,
            McpClient::number($row->last_used_at ?? null),
            is_string($row->redirect_uri ?? null) ? $row->redirect_uri : null,
        );
    }

    /** Active (its code exchanged), not revoked and not expired at `$now`. */
    public function isLive(int $now): bool
    {
        return $this->activatedAt !== null && $this->revokedAt === null && $this->expiresAt > $now;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : (is_int($value) ? (string) $value : '');
    }
}
