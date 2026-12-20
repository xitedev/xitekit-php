<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

use Xite\Xitekit\Core\Text;

/** @internal The guard arguments of a write call. */
final readonly class WriteArgs
{
    private function __construct(
        public bool $dryRun,
        public ?string $idempotencyKey,
        public bool $confirm,
        public ?string $reason,
        public ?string $confirmToken,
    ) {}

    /**
     * @param  array<string, mixed>  $common
     *
     * @throws ToolError
     */
    public static function parse(array $common): self
    {
        $bool = static fn (string $name): bool => match (true) {
            ! array_key_exists($name, $common) => false,
            is_bool($common[$name]) => $common[$name],
            default => throw self::mismatch(),
        };
        $text = static fn (string $name): ?string => match (true) {
            ! isset($common[$name]) => null,
            is_string($common[$name]) => $common[$name],
            default => throw self::mismatch(),
        };
        $args = new self($bool('dry_run'), $text('idempotency_key'), $bool('confirm'), $text('reason'), $text('confirm_token'));
        if ($args->idempotencyKey !== null && preg_match('/^[!-~]{16,64}$/D', $args->idempotencyKey) !== 1) {
            throw ToolError::invalid('idempotency_key', 'Use 16 to 64 visible ASCII characters.');
        }

        return $args;
    }

    /** @throws ToolError */
    public function confirmed(ToolKind $kind): void
    {
        $raw = $this->reason ?? '';
        if (Text::length($raw) > Tool::MAX_REASON_CHARS) {
            throw ToolError::invalid('reason', 'Keep the reason to '.Tool::MAX_REASON_CHARS.' characters.');
        }
        if (! $this->confirm || Text::length(Text::trim($raw)) < Tool::MIN_REASON_CHARS) {
            throw ToolError::of(ToolErrorCode::ConfirmRequired, 'Send confirm: true and a reason of at least '.Tool::MIN_REASON_CHARS.' characters.');
        }
        if ($kind === ToolKind::TwoStep && $this->confirmToken === null) {
            throw ToolError::of(ToolErrorCode::ConfirmRequired, 'Call with dry_run: true first, then send its confirm_token with the same arguments.');
        }
    }

    private static function mismatch(): ToolError
    {
        return ToolError::invalid('arguments', "The arguments do not match the tool's input schema.");
    }
}
