<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Xite\Xitekit\Core\Auth\McpLevel;

/**
 * One OAuth security event: `mcp.oauth.authorized`, `.denied`, `.connected` (first code
 * exchange), `.connection_ended` (`code_replay`, `refresh_reuse`, `refresh_foreign_client`,
 * `client_revoked`), `.connection_level`, `.connection_revoked`. Never a token, code, `state` or
 * redirect URI. Grants ended by {@see McpTokens::revokeAll()} or a cap of none are not entries
 * here: the application audits the change that caused it.
 */
final readonly class OAuthAudit
{
    public function __construct(
        public string $action,
        public Owner $owner,
        public string $clientId,
        public ?int $grantId = null,
        public ?McpLevel $level = null,
        public ?string $reason = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'action' => $this->action, 'user_type' => $this->owner->userType, 'user_id' => $this->owner->userId,
            'client_id' => $this->clientId, 'grant_id' => $this->grantId, 'level' => $this->level?->value, 'reason' => $this->reason,
        ];
    }
}
