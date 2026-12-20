<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Xite\Xitekit\Core\Mcp\OAuth\OAuthError;
use Xite\Xitekit\Core\Mcp\OAuth\TokenResponse;

/**
 * The outcome of a grant request: the answer and what to tell once the transaction committed.
 *
 * @internal
 */
final class TokenOutcome
{
    /** @var list<array{Grant, OAuthAudit, McpEvent}> */
    public array $notices = [];

    private function __construct(public readonly TokenResponse|OAuthError $answer) {}

    public static function invalid(): self
    {
        return new self(OAuthError::invalidGrant('the grant is invalid'));
    }

    public static function refused(OAuthError $error): self
    {
        return new self($error);
    }

    public static function answered(TokenResponse $answer): self
    {
        return new self($answer);
    }

    public function tell(Grant $grant, McpClient $client, McpEvent $event): self
    {
        $action = $event->kind === McpEventKind::Connected ? 'mcp.oauth.connected' : 'mcp.oauth.connection_ended';
        $this->notices[] = [$grant, new OAuthAudit($action, $grant->owner, $client->clientId, $grant->id, $event->level, $event->reason), $event];

        return $this;
    }
}
