<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

/**
 * Who calls: an OAuth grant or a personal token, and the actor behind it. Its {@see key()}
 * binds idempotency keys, confirm tokens, cursors and budgets, so a revoked grant's leftovers
 * reach nothing and two tokens of one actor never share them.
 */
final readonly class Principal
{
    private function __construct(public PrincipalKind $kind, public string $id, public string $actor) {}

    public static function grant(int|string $id, int|string $actor): self
    {
        return new self(PrincipalKind::Grant, (string) $id, (string) $actor);
    }

    public static function personal(int|string $id, int|string $actor): self
    {
        return new self(PrincipalKind::Personal, (string) $id, (string) $actor);
    }

    /** `grant:<id length>:<id>:<actor>` or `pat:…`. */
    public function key(): string
    {
        return $this->kind->value.':'.strlen($this->id).':'.$this->id.':'.$this->actor;
    }
}
