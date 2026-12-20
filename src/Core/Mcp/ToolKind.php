<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

use Xite\Xitekit\Core\Auth\McpLevel;

/** What a tool is, and so the level a call needs (D243 items 1 and 9). */
enum ToolKind: string
{
    /** Reads only. */
    case Read = 'read';
    /** Writes; `dry_run` and `idempotency_key`. */
    case Write = 'write';
    /** Deletes or cannot be undone; also `confirm` and `reason`. */
    case Destructive = 'destructive';
    /** Destructive, and also the dry run's `confirm_token`. */
    case TwoStep = 'two_step';

    public function level(): McpLevel
    {
        return match ($this) {
            self::Read => McpLevel::Read,
            self::Write => McpLevel::Write,
            self::Destructive, self::TwoStep => McpLevel::Full,
        };
    }

    /** @return list<string> the guard arguments of the kind */
    public function commonArgs(): array
    {
        return match ($this) {
            self::Read => [],
            self::Write => ['dry_run', 'idempotency_key'],
            self::Destructive => ['dry_run', 'idempotency_key', 'confirm', 'reason'],
            self::TwoStep => ['dry_run', 'idempotency_key', 'confirm', 'reason', 'confirm_token'],
        };
    }
}
