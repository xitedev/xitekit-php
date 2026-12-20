<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

/** The outcome of reserving an idempotency key, with the stored answer or error to replay. */
final readonly class Reserved
{
    private function __construct(public ReservedKind $kind, public mixed $answer = null, public ?ToolError $error = null) {}

    public static function fresh(): self
    {
        return new self(ReservedKind::Fresh);
    }

    public static function replay(mixed $answer): self
    {
        return new self(ReservedKind::Replay, $answer);
    }

    public static function replayError(ToolError $error): self
    {
        return new self(ReservedKind::ReplayError, null, $error);
    }

    public static function running(): self
    {
        return new self(ReservedKind::Running);
    }

    public static function mismatch(): self
    {
        return new self(ReservedKind::Mismatch);
    }
}
