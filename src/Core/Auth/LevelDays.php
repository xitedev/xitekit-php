<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use InvalidArgumentException;

/** Longest lifetime per level, in days, 1 to 365 each (`grantDays`, `limits.maxDays`). */
final readonly class LevelDays
{
    private function __construct(public int $read, public int $write, public int $full) {}

    public static function of(int $read, int $write, int $full): self
    {
        foreach ([$read, $write, $full] as $days) {
            if ($days < 1 || $days > Mcp::MAX_DAYS) {
                throw new InvalidArgumentException('every lifetime is 1 to '.Mcp::MAX_DAYS.' days');
            }
        }

        return new self($read, $write, $full);
    }

    public function days(McpLevel $level): int
    {
        return match ($level) {
            McpLevel::Read => $this->read,
            McpLevel::Write => $this->write,
            McpLevel::Full => $this->full,
        };
    }

    /** @return array{read: int, write: int, full: int} */
    public function toArray(): array
    {
        return ['read' => $this->read, 'write' => $this->write, 'full' => $this->full];
    }
}
