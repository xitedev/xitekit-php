<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

use RuntimeException;
use Throwable;

/**
 * The error of a tool call, as the agent sees it: a stable code, a message (never a secret or
 * an internal cause), field errors, blockers and `retry_after`. Throw it from a tool. An
 * internal error keeps its cause only as the previous exception, for the log.
 */
final class ToolError extends RuntimeException
{
    /**
     * @param  array<string, list<string>>|null  $fieldErrors
     */
    public function __construct(
        public readonly ToolErrorCode $kind,
        string $message,
        public readonly ?array $fieldErrors = null,
        public readonly mixed $blockers = null,
        public readonly ?int $retryAfter = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function of(ToolErrorCode $kind, string $message): self
    {
        return new self($kind, $message);
    }

    /** An unknown tool, or one the actor's permissions leave out: one answer for both. */
    public static function unknownTool(): self
    {
        return new self(ToolErrorCode::Forbidden, 'Unknown tool, or not available to this token.');
    }

    /** Arguments that do not match, under `$field`. */
    public static function invalid(string $field, string $message): self
    {
        return new self(ToolErrorCode::Invalid, 'The arguments are invalid.', [$field => [$message]]);
    }

    public static function notFound(string $message = 'Not found.'): self
    {
        return new self(ToolErrorCode::NotFound, $message);
    }

    /** The action's own rules refuse it now, with its blockers. */
    public static function blocked(string $message, mixed $blockers = null): self
    {
        return new self(ToolErrorCode::Blocked, $message, null, $blockers);
    }

    public static function rateLimited(int $retryAfter): self
    {
        return new self(ToolErrorCode::RateLimited, 'Too many tool calls; retry later.', null, null, max(1, $retryAfter));
    }

    /** An internal error: the message says nothing of the cause, which stays for the log. */
    public static function internal(?Throwable $cause = null): self
    {
        return new self(ToolErrorCode::Internal, 'Internal error.', null, null, null, $cause);
    }

    /** @return array<string, mixed> the error as the agent reads it */
    public function toArray(): array
    {
        return array_filter([
            'code' => $this->kind->value,
            'message' => $this->getMessage(),
            'field_errors' => $this->fieldErrors,
            'blockers' => $this->blockers,
            'retry_after' => $this->retryAfter,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * An error a store kept (`toArray()`), for a replay; anything else is internal.
     *
     * @param  array<array-key, mixed>  $stored
     */
    public static function fromArray(array $stored): self
    {
        $code = is_string($stored['code'] ?? null) ? ToolErrorCode::tryFrom($stored['code']) : null;
        $message = $stored['message'] ?? null;
        if ($code === null || ! is_string($message)) {
            return self::internal();
        }
        $fields = $stored['field_errors'] ?? null;
        $retry = $stored['retry_after'] ?? null;

        return new self(
            $code,
            $message,
            is_array($fields) ? self::fieldList($fields) : null,
            $stored['blockers'] ?? null,
            is_int($retry) ? $retry : null,
        );
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @return array<string, list<string>>
     */
    private static function fieldList(array $fields): array
    {
        $list = [];
        foreach ($fields as $name => $messages) {
            $list[(string) $name] = is_array($messages) ? array_values(array_filter($messages, is_string(...))) : [];
        }

        return $list;
    }
}
