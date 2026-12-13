<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

/** One option of a select (`common.schema.json#/$defs/option`). */
final readonly class SelectOption
{
    private function __construct(
        public string|bool|int $value,
        public string $label,
        public bool $disabled,
        public ?int $depth,
        public ?string $icon,
        public ?string $color,
    ) {}

    public static function of(string|bool|int $value, string $label, bool $disabled = false, ?int $depth = null, ?string $icon = null, ?string $color = null): self
    {
        return new self(
            Check::scalar($value, 'option value'),
            Check::plainText($label, 'option label'),
            $disabled,
            $depth === null ? null : Check::between($depth, 0, PHP_INT_MAX, 'option depth'),
            $icon === null ? null : Check::icon($icon),
            $color === null ? null : Check::color($color),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'value' => $this->value,
            'label' => $this->label,
            'disabled' => $this->disabled ? true : null,
            'depth' => $this->depth,
            'icon' => $this->icon,
            'color' => $this->color,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
