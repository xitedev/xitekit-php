<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

/**
 * An MCP access level (D241, D243 item 1): `read` reaches read tools, `write` also write tools,
 * `full` also destructive tools. A tool also needs the actor's permission.
 */
enum McpLevel: string
{
    case Read = 'read';
    case Write = 'write';
    case Full = 'full';

    /** @return list<self> the three levels, lowest first */
    public static function all(): array
    {
        return [self::Read, self::Write, self::Full];
    }

    public function rank(): int
    {
        return match ($this) {
            self::Read => 0,
            self::Write => 1,
            self::Full => 2,
        };
    }

    public function atMost(self $other): bool
    {
        return $this->rank() <= $other->rank();
    }

    public function min(self $other): self
    {
        return $this->atMost($other) ? $this : $other;
    }

    /** The OAuth scope of the level: `mcp:read`, `mcp:write` or `mcp:full`. */
    public function scope(): string
    {
        return 'mcp:'.$this->value;
    }

    /**
     * The highest level a space-separated OAuth `scope` asks for (`offline_access` and unknown
     * values ignored, case-sensitive), or null when it names no `mcp:*` scope.
     */
    public static function fromScopes(string $scope): ?self
    {
        $found = null;
        foreach (explode(' ', $scope) as $value) {
            $level = str_starts_with($value, 'mcp:') ? self::tryFrom(substr($value, 4)) : null;
            if ($level !== null && ($found === null || $found->rank() < $level->rank())) {
                $found = $level;
            }
        }

        return $found;
    }

    /**
     * The level a call runs at: the token's level capped by the actor's cap now (D243 item 2);
     * null when the actor may hold no MCP access, and the call answers `401`.
     */
    public static function effective(self $token, McpMaxLevel $cap): ?self
    {
        $max = $cap->level();

        return $max === null ? null : $token->min($max);
    }
}
