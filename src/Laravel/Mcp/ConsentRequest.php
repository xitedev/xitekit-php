<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Xite\Xitekit\Core\Auth\McpLevel;

/** An authorization request stored for the consent decision, as {@see McpConsent} reads it back. */
final readonly class ConsentRequest
{
    private function __construct(
        public int $id,
        public string $sessionHash,
        public string $ownerKey,
        public int $clientRef,
        public string $redirectUri,
        public string $codeChallenge,
        public string $resource,
        public ?string $state,
        public McpLevel $level,
        public int $expiresAt,
        public bool $used,
    ) {}

    /** The row as the request table stores it; null for a row that does not read back. */
    public static function fromRow(object $row): ?self
    {
        $text = static fn (string $name): ?string => is_string($row->{$name} ?? null) ? $row->{$name} : null;
        $id = McpClient::number($row->id ?? null);
        $clientRef = McpClient::number($row->client_ref ?? null);
        $expiresAt = McpClient::number($row->expires_at ?? null);
        $level = McpLevel::tryFrom($text('level') ?? '');
        $fields = [$text('session_hash'), $text('owner_key'), $text('redirect_uri'), $text('code_challenge'), $text('resource')];
        if ($id === null || $clientRef === null || $expiresAt === null || $level === null || in_array(null, $fields, true)) {
            return null;
        }
        [$sessionHash, $ownerKey, $redirectUri, $codeChallenge, $resource] = $fields;

        return new self($id, $sessionHash, $ownerKey, $clientRef, $redirectUri, $codeChallenge, $resource, $text('state'), $level, $expiresAt, ($row->used_at ?? null) !== null);
    }
}
