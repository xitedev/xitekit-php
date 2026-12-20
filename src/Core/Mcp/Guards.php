<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

/**
 * What the framework provides to the write guards: durable, shared storage (idempotency keys,
 * spent confirm tokens), authenticated encryption and the clock.
 *
 * A tool keeps the rule {@see Settle} relies on: it throws `invalid`, `forbidden`,
 * `not_found`, `blocked`, `conflict` or `rate_limited` only before it writes. A two-step tool's
 * apply checks its rules again inside its own transaction: the preview it is compared against
 * is a moment earlier.
 */
interface Guards
{
    /**
     * Reserves `$key` of `$principal` for `$tool` with `$argsSha256`, atomically. Keys live at
     * least 24 hours. A reservation never settled answers {@see Reserved::running()} for the
     * key's whole life and is never reserved anew: its outcome is unknown. Store a keyed digest
     * of `$argsSha256` (an HMAC with the application key) if others may read the store.
     *
     * @throws ToolError
     */
    public function reserve(string $principal, string $key, string $tool, string $argsSha256): Reserved;

    /** @throws ToolError */
    public function settle(string $principal, string $key, Settle $outcome): void;

    /**
     * Encrypts and authenticates `$claims` into an opaque string.
     *
     * @throws ToolError
     */
    public function seal(ConfirmClaims $claims): string;

    /** The claims of a sealed string, or null when it is forged or not one. */
    public function open(string $sealed): ?ConfirmClaims;

    /**
     * Marks `$nonce` spent, atomically: true the first time only. Keep the mark at least until
     * `$expiresAt` plus a minute.
     *
     * @throws ToolError
     */
    public function spendOnce(string $nonce, int $expiresAt): bool;

    /** Unix seconds now. */
    public function clock(): int;
}
