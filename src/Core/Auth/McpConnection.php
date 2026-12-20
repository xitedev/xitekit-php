<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Key;

/** An OAuth connection (grant) of the actor (`form.schema.json#/$defs/mcpConnection`, D242). */
final class McpConnection
{
    private ?string $lastUsedAt = null;

    /** @var list<McpItemAction> */
    private array $actions = [McpItemAction::Level, McpItemAction::Revoke];

    private function __construct(
        public readonly Key $id,
        private readonly McpClient $client,
        public readonly McpLevel $level,
        private readonly string $createdAt,
        private readonly string $expiresAt,
    ) {}

    public static function of(int|string|Key $id, McpClient $client, McpLevel $level, string|\DateTimeInterface $createdAt, string|\DateTimeInterface $expiresAt): self
    {
        return new self($id instanceof Key ? $id : Key::of($id), $client, $level, Check::instant($createdAt, 'createdAt'), Check::instant($expiresAt, 'expiresAt'));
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

    public function problem(): ?string
    {
        $twice = Mcp::twice(array_map(static fn (McpItemAction $action): string => $action->value, $this->actions));

        return $twice === null ? null : "connection `{$this->id->value}`: `actions` {$twice}";
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id->value,
            'client' => $this->client->toArray(),
            'level' => $this->level->value,
            'createdAt' => $this->createdAt,
            'lastUsedAt' => $this->lastUsedAt,
            'expiresAt' => $this->expiresAt,
            'actions' => array_map(static fn (McpItemAction $action): string => $action->value, $this->actions),
        ], static fn (mixed $value): bool => $value !== null);
    }
}
