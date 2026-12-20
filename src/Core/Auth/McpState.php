<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use InvalidArgumentException;
use Xite\Xitekit\Core\InvalidPayload;

/**
 * The actor's MCP access on a `profile.mcp` page (`form.schema.json#/$defs/mcpState`, D242): the
 * MCP URL, the cap, how create and a raise re-authenticate, the personal tokens and connected
 * agents (without secrets), the limits and the page actions. `create` is offered while the cap
 * is not `none` and the token limit is not reached; at `none` every item offers only `revoke`.
 */
final class McpState
{
    /** @var list<McpPageAction> */
    private array $actions = [];

    /**
     * @param  list<McpToken>  $tokens
     * @param  list<McpConnection>  $connections
     */
    private function __construct(
        private readonly string $mcpUrl,
        public readonly McpMaxLevel $maxLevel,
        public readonly McpReauth $reauth,
        private readonly array $tokens,
        private readonly array $connections,
        private readonly McpLimits $limits,
    ) {}

    /**
     * @param  list<McpToken>  $tokens
     * @param  list<McpConnection>  $connections
     */
    public static function of(string $mcpUrl, McpMaxLevel $maxLevel, McpReauth $reauth, array $tokens, array $connections, ?McpLimits $limits = null): self
    {
        if (! Mcp::isMcpUrl($mcpUrl)) {
            throw new InvalidArgumentException('mcp: `mcpUrl` is an absolute https URL without a query or fragment (D242)');
        }
        if (count($tokens) > Mcp::MAX_ITEMS || count($connections) > Mcp::MAX_ITEMS) {
            throw new InvalidArgumentException('mcp: at most '.Mcp::MAX_ITEMS.' tokens and '.Mcp::MAX_ITEMS.' connections');
        }
        $limits ??= McpLimits::defaults();
        $tokens = array_map(static fn (McpToken $token): McpToken => clone $token, $tokens);
        $connections = array_map(static fn (McpConnection $connection): McpConnection => clone $connection, $connections);
        if ($maxLevel === McpMaxLevel::None) {
            foreach ($tokens as $token) {
                $token->actions(...(in_array(McpItemAction::Revoke, $token->offered(), true) ? [McpItemAction::Revoke] : []));
            }
            foreach ($connections as $connection) {
                $connection->actions(...(in_array(McpItemAction::Revoke, $connection->offered(), true) ? [McpItemAction::Revoke] : []));
            }
        }
        $state = new self($mcpUrl, $maxLevel, $reauth, $tokens, $connections, $limits);
        if ($maxLevel !== McpMaxLevel::None && count($tokens) < $limits->tokens) {
            $state->actions = [McpPageAction::Create];
        }

        return $state;
    }

    public function offersCreate(): bool
    {
        return in_array(McpPageAction::Create, $this->actions, true);
    }

    public function problem(): ?string
    {
        foreach ($this->tokens as $token) {
            $problem = $token->problem();
            if ($problem !== null) {
                return $problem;
            }
        }
        foreach ($this->connections as $connection) {
            $problem = $connection->problem();
            if ($problem !== null) {
                return $problem;
            }
        }
        $twice = Mcp::twice(array_map(static fn (McpToken $token): string => (string) $token->id->value, $this->tokens));
        if ($twice !== null) {
            return "mcp.tokens: {$twice}; ids are unique (D242)";
        }
        $twice = Mcp::twice(array_map(static fn (McpConnection $connection): string => (string) $connection->id->value, $this->connections));
        if ($twice !== null) {
            return "mcp.connections: {$twice}; ids are unique (D242)";
        }
        $max = $this->maxLevel->level();
        $items = array_merge(
            array_map(static fn (McpToken $token): array => [$token->id->value, $token->level, $token->offered()], $this->tokens),
            array_map(static fn (McpConnection $connection): array => [$connection->id->value, $connection->level, $connection->offered()], $this->connections),
        );
        foreach ($items as [$id, $level, $actions]) {
            $offersLevel = in_array(McpItemAction::Level, $actions, true);
            if ($max === null && $offersLevel) {
                return "mcp: `{$id}` offers level at maxLevel none; only revoke (D242)";
            }
            if ($max !== null && ! $level->atMost($max) && ! $offersLevel) {
                return "mcp: `{$id}` is above maxLevel without the level action; the actor can always lower it (D242)";
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $problem = $this->problem();
        if ($problem !== null) {
            throw new InvalidPayload($problem);
        }

        return [
            'mcpUrl' => $this->mcpUrl,
            'maxLevel' => $this->maxLevel->value,
            'reauth' => $this->reauth->value,
            'tokens' => array_map(static fn (McpToken $token): array => $token->toArray(), $this->tokens),
            'connections' => array_map(static fn (McpConnection $connection): array => $connection->toArray(), $this->connections),
            'limits' => $this->limits->toArray(),
            'actions' => array_map(static fn (McpPageAction $action): string => $action->value, $this->actions),
        ];
    }
}
