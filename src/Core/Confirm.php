<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

/** A confirmation before a command runs (`common.schema.json#/$defs/confirm`). */
final readonly class Confirm
{
    /** @param array<string, string|bool>|null $dialog */
    private function __construct(private string|false|null $text, private ?array $dialog) {}

    /** A plain confirmation text. */
    public static function text(string $message): self
    {
        return new self(Check::plainText($message, 'confirm text'), null);
    }

    /** A confirmation dialog. */
    public static function dialog(string $message, ?string $title = null, ?string $confirmLabel = null, ?string $cancelLabel = null, bool $danger = false): self
    {
        /** @var array<string, string|bool> $dialog */
        $dialog = array_filter([
            'message' => Check::plainText($message, 'confirm message'),
            'title' => $title === null ? null : Check::plainText($title, 'confirm title'),
            'confirmLabel' => $confirmLabel === null ? null : Check::plainText($confirmLabel, 'confirm label'),
            'cancelLabel' => $cancelLabel === null ? null : Check::plainText($cancelLabel, 'cancel label'),
            'danger' => $danger ? true : null,
        ], static fn (mixed $value): bool => $value !== null);

        return new self(null, $dialog);
    }

    /** No confirmation, also where the renderer would ask by default (D87). */
    public static function off(): self
    {
        return new self(false, null);
    }

    /** Whether this is `false`: no confirmation. */
    public function isOff(): bool
    {
        return $this->text === false;
    }

    /**
     * Every text it shows, by wire name (`message` for a plain text).
     *
     * @return array<string, string>
     */
    public function texts(): array
    {
        if ($this->dialog === null) {
            return is_string($this->text) ? ['message' => $this->text] : [];
        }

        return array_filter($this->dialog, is_string(...));
    }

    /** @return string|false|array<string, string|bool> */
    public function toWire(): string|false|array
    {
        return $this->dialog ?? $this->text ?? false;
    }
}
