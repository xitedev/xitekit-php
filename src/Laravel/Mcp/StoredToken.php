<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Mcp\Principal;
use Xite\Xitekit\Core\Mcp\TokenKind;

/** A stored MCP token, without its secret. */
final readonly class StoredToken
{
    public function __construct(
        public int $id,
        public TokenKind $kind,
        public string $prefix,
        public Owner $owner,
        public ?int $grantId,
        public ?string $name,
        /** For an access token: the lower of its own level and its grant's, read live. */
        public McpLevel $level,
        public int $createdAt,
        public int $expiresAt,
        public ?int $lastUsedAt,
        public ?string $lastIp,
    ) {}

    /** The row as the token table stores it; null for a row that reaches nothing (an unknown kind, level or owner). */
    public static function fromRow(object $row, ?string $grantLevel = null): ?self
    {
        $kind = TokenKind::tryFrom(self::text($row->kind ?? null));
        $level = McpLevel::tryFrom(self::text($row->level ?? null));
        $owner = Owner::fromParts(self::text($row->user_type ?? null), self::text($row->user_id ?? null));
        if ($kind === null || $level === null || $owner === null) {
            return null;
        }
        if ($grantLevel !== null) {
            $grant = McpLevel::tryFrom($grantLevel);
            if ($grant === null) {
                return null;
            }
            $level = $level->min($grant);
        }

        return new self(
            self::number($row->id ?? null) ?? 0,
            $kind,
            self::text($row->prefix ?? null),
            $owner,
            self::number($row->grant_id ?? null),
            is_string($row->name ?? null) ? $row->name : null,
            $level,
            self::number($row->created_at ?? null) ?? 0,
            self::number($row->expires_at ?? null) ?? 0,
            self::number($row->last_used_at ?? null),
            is_string($row->last_ip ?? null) ? $row->last_ip : null,
        );
    }

    /** The principal the token's calls run as: the grant of an access token, else the token itself. */
    public function principal(): ?Principal
    {
        return match ($this->kind) {
            TokenKind::Personal => Principal::personal($this->id, $this->owner->userId),
            TokenKind::Access => $this->grantId === null ? null : Principal::grant($this->grantId, $this->owner->userId),
            TokenKind::Refresh => null,
        };
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : (is_int($value) ? (string) $value : '');
    }

    private static function number(mixed $value): ?int
    {
        return is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? (int) $value : null);
    }
}
