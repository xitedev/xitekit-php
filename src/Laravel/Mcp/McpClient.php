<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

/** A stored OAuth client, without its secret. */
final readonly class McpClient
{
    /** @param list<string> $redirectUris */
    public function __construct(
        public int $id,
        public string $clientId,
        /** `cimd` or `preregistered`. */
        public string $kind,
        /** The display name (sanitised). */
        public string $name,
        /** An `https` home page, shown as text. */
        public ?string $clientUri,
        /** The exact redirect URIs. */
        public array $redirectUris,
        /** `none` (public) or `secret` (confidential). */
        public string $authMethod,
        /** When it was disabled; a disabled client's tokens stop working. */
        public ?int $disabledAt,
    ) {}

    /** The row as the client table stores it; an unreadable redirect list reads as none. */
    public static function fromRow(object $row): self
    {
        $uris = is_string($row->redirect_uris ?? null) ? json_decode($row->redirect_uris, true) : null;
        $uris = is_array($uris) ? array_values(array_filter($uris, is_string(...))) : [];

        return new self(
            self::number($row->id ?? null) ?? 0,
            self::text($row->client_id ?? null),
            self::text($row->kind ?? null),
            self::text($row->name ?? null),
            is_string($row->client_uri ?? null) ? $row->client_uri : null,
            $uris,
            self::text($row->auth_method ?? null),
            self::number($row->disabled_at ?? null),
        );
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /** A stored integer, which some drivers return as text. */
    public static function number(mixed $value): ?int
    {
        return is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? (int) $value : null);
    }

    /** Whether it authenticates with a secret. */
    public function isConfidential(): bool
    {
        return $this->authMethod === 'secret';
    }

    public function isDisabled(): bool
    {
        return $this->disabledAt !== null;
    }
}
