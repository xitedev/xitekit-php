<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

/** How a reserved call ended, for {@see Guards::settle()}. */
final readonly class Settle
{
    private function __construct(public SettleKind $kind, public mixed $answer = null, public ?ToolError $error = null) {}

    /** It answered: store the answer for replay. */
    public static function answer(mixed $answer): self
    {
        return new self(SettleKind::Answer, $answer);
    }

    /**
     * It failed in a way that may follow a write (`upstream_error`, `internal`): store the error
     * for replay, so a retry with the key never writes twice.
     */
    public static function failed(ToolError $error): self
    {
        return new self(SettleKind::Failed, null, $error);
    }

    /** It failed before writing: free the key. */
    public static function free(): self
    {
        return new self(SettleKind::Free);
    }
}
