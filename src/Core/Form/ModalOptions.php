<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

/** How a modal form opens (`common.schema.json#/$defs/modalOptions`). */
final class ModalOptions
{
    /** @var array<string, string|bool> */
    private array $wire = [];

    public static function make(): self
    {
        return new self;
    }

    public static function slideover(ModalSide $side = ModalSide::Right): self
    {
        return (new self)->mode(ModalMode::Slideover)->side($side);
    }

    public function mode(ModalMode $mode): self
    {
        $this->wire['mode'] = $mode->value;

        return $this;
    }

    public function side(ModalSide $side): self
    {
        $this->wire['side'] = $side->value;

        return $this;
    }

    public function maxWidth(ModalWidth $width): self
    {
        $this->wire['maxWidth'] = $width->value;

        return $this;
    }

    public function closeOnEscape(bool $close = true): self
    {
        $this->wire['closeOnEscape'] = $close;

        return $this;
    }

    public function closeOnClickAway(bool $close = true): self
    {
        $this->wire['closeOnClickAway'] = $close;

        return $this;
    }

    public function destroyOnClose(bool $destroy = true): self
    {
        $this->wire['destroyOnClose'] = $destroy;

        return $this;
    }

    public function skipPrevious(bool $skip = true): self
    {
        $this->wire['skipPrevious'] = $skip;

        return $this;
    }

    public function confirmDirtyClose(bool $confirm = true): self
    {
        $this->wire['confirmDirtyClose'] = $confirm;

        return $this;
    }

    /** @return array<string, string|bool> */
    public function toArray(): array
    {
        return $this->wire;
    }
}
