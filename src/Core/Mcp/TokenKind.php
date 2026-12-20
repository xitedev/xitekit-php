<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

/** What an MCP token is for; its secret starts with the kind's prefix (D243 item 3). */
enum TokenKind: string
{
    /** A personal token the actor created in the profile. */
    case Personal = 'personal';
    /** An OAuth access token, at most 1 hour. */
    case Access = 'access';
    /** An OAuth refresh token, rotating. */
    case Refresh = 'refresh';

    public function prefix(): string
    {
        return match ($this) {
            self::Personal => 'xkmcp_pat_',
            self::Access => 'xkmcp_at_',
            self::Refresh => 'xkmcp_rt_',
        };
    }

    /** The kind whose prefix `$secret` carries. */
    public static function ofSecret(#[\SensitiveParameter] string $secret): ?self
    {
        foreach (self::cases() as $kind) {
            if (str_starts_with($secret, $kind->prefix())) {
                return $kind;
            }
        }

        return null;
    }
}
