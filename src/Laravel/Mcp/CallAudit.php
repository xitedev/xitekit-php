<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Xite\Xitekit\Core\Mcp\Principal;
use Xite\Xitekit\Core\Mcp\ToolErrorCode;

/** One audited tool call (D243 item 10). Never a token; the arguments are redacted. */
final readonly class CallAudit
{
    public function __construct(
        /** The tool, or `unknown` for a name the call does not reach. */
        public string $tool,
        public Principal $principal,
        /** The client's `X-Request-Id` when it is safely shaped, else a random one; for correlation only. */
        public string $requestId,
        /** The arguments, redacted and capped. */
        public mixed $args,
        /** `ok`, `denied`, `invalid` or `error`. */
        public string $outcome,
        public ?ToolErrorCode $errorCode,
        public int $durationMs,
        /** The stored answer or error of an earlier call with the same idempotency key. */
        public bool $replayed,
        public bool $dryRun,
        /** Rate-limited calls of this principal in the minute this entry stands for (one entry per principal and minute). */
        public bool $throttled,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'tool' => $this->tool, 'principal' => $this->principal->key(), 'request_id' => $this->requestId,
            'args' => $this->args, 'outcome' => $this->outcome, 'error_code' => $this->errorCode?->value,
            'duration_ms' => $this->durationMs, 'replayed' => $this->replayed, 'dry_run' => $this->dryRun, 'throttled' => $this->throttled,
        ];
    }
}
