<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Key;

/**
 * A personal MCP token of the actor (`form.schema.json#/$defs/mcpToken`): name, level, the
 * shown prefix (`xkmcp_pat_` and at most 4 characters), instants and actions. Never the secret.
 */
final class McpToken
{
    private ?string $lastUsedAt = null;

    /** @var list<McpItemAction> */
    private array $actions = [McpItemAction::Level, McpItemAction::Revoke];

    private function __construct(
        public readonly Key $id,
        private readonly string $name,
        public readonly McpLevel $level,
        private readonly string $prefix,
        private readonly string $createdAt,
        private readonly string $expiresAt,
    ) {}

    public static function of(int|string|Key $id, string $name, McpLevel $level, string $prefix, string|\DateTimeInterface $createdAt, string|\DateTimeInterface $expiresAt): self
    {
        $key = $id instanceof Key ? $id : Key::of($id);
        if (! Mcp::isDisplayText($name, Mcp::MAX_TOKEN_NAME)) {
            throw new InvalidArgumentException("token `{$key->value}`: `name` is 1 to ".Mcp::MAX_TOKEN_NAME.' characters');
        }
        if (! Mcp::isTokenPrefix($prefix)) {
            throw new InvalidArgumentException("token `{$key->value}`: `prefix` is `xkmcp_pat_` and at most ".Mcp::MAX_PREFIX_SECRET_CHARS.' characters of the secret (D242)');
        }

        return new self($key, $name, $level, $prefix, Check::instant($createdAt, 'createdAt'), Check::instant($expiresAt, 'expiresAt'));
    }

    public function lastUsedAt(string|\DateTimeInterface|null $instant): self
    {
        $this->lastUsedAt = $instant === null ? null : Check::instant($instant, 'lastUsedAt');

        return $this;
    }

    public function actions(McpItemAction ...$actions): self
    {
        $this->actions = array_values($actions);

        return $this;
    }

    /** @return list<McpItemAction> */
    public function offered(): array
    {
        return $this->actions;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function problem(): ?string
    {
        $twice = Mcp::twice(array_map(static fn (McpItemAction $action): string => $action->value, $this->actions));

        return $twice === null ? null : "token `{$this->id->value}`: `actions` {$twice}";
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id->value,
            'name' => $this->name,
            'level' => $this->level->value,
            'prefix' => $this->prefix,
            'createdAt' => $this->createdAt,
            'lastUsedAt' => $this->lastUsedAt,
            'expiresAt' => $this->expiresAt,
            'actions' => array_map(static fn (McpItemAction $action): string => $action->value, $this->actions),
        ], static fn (mixed $value): bool => $value !== null);
    }
}
