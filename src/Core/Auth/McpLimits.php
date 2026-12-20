<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use InvalidArgumentException;

/** The profile's caps: personal tokens per actor (0 to 100) and the longest lifetime per level. */
final readonly class McpLimits
{
    private function __construct(public int $tokens, public LevelDays $maxDays) {}

    public static function of(int $tokens, LevelDays $maxDays): self
    {
        if ($tokens < 0 || $tokens > 100) {
            throw new InvalidArgumentException('mcp: `limits.tokens` is 0 to 100');
        }

        return new self($tokens, $maxDays);
    }

    /** 20 tokens; 365, 90 and 30 days. */
    public static function defaults(): self
    {
        return new self(20, LevelDays::of(365, 90, 30));
    }

    /** @return array{tokens: int, maxDays: array{read: int, write: int, full: int}} */
    public function toArray(): array
    {
        return ['tokens' => $this->tokens, 'maxDays' => $this->maxDays->toArray()];
    }
}
