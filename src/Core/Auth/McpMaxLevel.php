<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

/** `mcp.maxLevel` (D242): the highest level the actor may hold now, or `none`. */
enum McpMaxLevel: string
{
    case None = 'none';
    case Read = 'read';
    case Write = 'write';
    case Full = 'full';

    public static function of(?McpLevel $level): self
    {
        return match ($level) {
            null => self::None,
            McpLevel::Read => self::Read,
            McpLevel::Write => self::Write,
            McpLevel::Full => self::Full,
        };
    }

    /** The level this cap allows at most, or null for `none`. */
    public function level(): ?McpLevel
    {
        return match ($this) {
            self::None => null,
            self::Read => McpLevel::Read,
            self::Write => McpLevel::Write,
            self::Full => McpLevel::Full,
        };
    }

    public function allows(McpLevel $level): bool
    {
        $max = $this->level();

        return $max !== null && $level->atMost($max);
    }
}
