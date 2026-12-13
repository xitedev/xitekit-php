<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;

/** A line between menu entries (`$defs/divider`). */
final class MenuDivider extends MenuEntry
{
    /** @throws InvalidArgumentException */
    public static function make(string $id): self
    {
        return new self(Check::identifier($id, 'menu divider id'));
    }

    public function toWire(): array
    {
        return ['type' => 'divider', 'id' => $this->id];
    }
}
