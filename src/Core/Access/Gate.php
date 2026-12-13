<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Access;

/**
 * Visibility of one entry, never serialized. The spec has no hidden flag for columns, commands
 * or menu entries: an entry the actor may not use is absent from the JSON.
 */
final class Gate
{
    private bool $hidden = false;

    /** @var list<string> */
    private array $required = [];

    /** Some actor may not see the entry: a `can()` or `visibleIf()` was declared. */
    private bool $conditional = false;

    public function visibleIf(bool $visible): void
    {
        $this->hidden = $this->hidden || ! $visible;
        $this->conditional = true;
    }

    public function require(string $permission): void
    {
        $this->required[] = $permission;
        $this->conditional = true;
    }

    public function isConditional(): bool
    {
        return $this->conditional;
    }

    public function markConditional(): void
    {
        $this->conditional = true;
    }

    public function authorize(Permissions $permissions): void
    {
        foreach ($this->required as $permission) {
            $this->hidden = $this->hidden || ! $permissions->allows($permission);
        }
        $this->required = [];
    }

    /**
     * Whether the entry is sent.
     *
     * @throws UnresolvedPermission while a permission is unresolved on a visible entry
     */
    public function check(): bool
    {
        if ($this->hidden) {
            return false;
        }
        if ($this->required !== []) {
            throw new UnresolvedPermission($this->required[0]);
        }

        return true;
    }

    public function isVisible(): bool
    {
        return ! $this->hidden && $this->required === [];
    }
}
