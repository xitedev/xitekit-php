<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Access;

/**
 * `visibleIf()` and `can()` for a builder entry. A hidden entry is absent from the JSON; an
 * entry with an unresolved permission fails the render instead of leaking.
 */
trait Gated
{
    private ?Gate $gate = null;

    /** Keep this entry only when `$visible` is true (evaluated on the server). */
    public function visibleIf(bool $visible): static
    {
        $this->gate()->visibleIf($visible);

        return $this;
    }

    /** Keep this entry only when the actor holds `$permission`; resolve with `authorize()`. */
    public function can(string $permission): static
    {
        $this->gate()->require($permission);

        return $this;
    }

    public function isVisible(): bool
    {
        return $this->gate()->isVisible();
    }

    public function gate(): Gate
    {
        return $this->gate ??= new Gate;
    }
}
