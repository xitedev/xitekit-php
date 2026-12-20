<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

use stdClass;

/** @internal The confirm token of one two-step call. */
final readonly class Confirm
{
    public function __construct(private Guards $guards, private string $principal, private string $tool, private string $argsSha256) {}

    /**
     * The dry run's answer with a confirm token, unless it has blockers. A two-step tool's dry
     * run answers an object (a non-empty associative array or `stdClass`).
     *
     * @throws ToolError
     */
    public function mint(mixed $preview): stdClass
    {
        if (! $preview instanceof stdClass) {
            throw ToolError::internal();
        }
        $blockers = $preview->blockers ?? null;
        $blocked = $blockers !== null && (! is_array($blockers) || $blockers !== []);
        $answer = clone $preview;
        if (! $blocked) {
            $claims = new ConfirmClaims(
                ConfirmClaims::KIND,
                $this->principal,
                $this->tool,
                $this->argsSha256,
                Redact::canonicalSha256($preview),
                $this->guards->clock() + ConfirmClaims::TTL_SECONDS,
                bin2hex(random_bytes(16)),
            );
            $answer->confirm_token = $this->guards->seal($claims);
            $answer->confirm_expires_in_seconds = ConfirmClaims::TTL_SECONDS;
        }

        return $answer;
    }

    /** @throws ToolError */
    public function open(string $sealed): ConfirmClaims
    {
        $claims = $this->guards->open($sealed);
        if ($claims === null
            || $claims->kind !== ConfirmClaims::KIND
            || ! hash_equals($claims->principal, $this->principal)
            || $claims->tool !== $this->tool
            || ! hash_equals($claims->argsSha256, $this->argsSha256)
            || $claims->expiresAt <= $this->guards->clock()) {
            throw self::invalid();
        }

        return $claims;
    }

    /** @throws ToolError */
    public function spend(ConfirmClaims $claims, mixed $preview): void
    {
        if (! $this->guards->spendOnce($claims->nonce, $claims->expiresAt)) {
            throw self::invalid();
        }
        if (! hash_equals($claims->previewSha256, Redact::canonicalSha256($preview))) {
            throw ToolError::of(ToolErrorCode::Conflict, 'The records changed since the dry run: run it again and confirm its new token.');
        }
    }

    private static function invalid(): ToolError
    {
        return ToolError::of(ToolErrorCode::ConfirmInvalid, 'The confirm token is invalid, expired or used.');
    }
}
