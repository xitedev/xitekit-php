<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Access;

/**
 * Visibility of one entry, never serialized. The spec has no hidden flag for columns, commands
 * or menu entries: an entry the actor may not use is absent from the JSON.
 *
 * `authorize()` resolves the required permissions for one actor; calling it again for another
 * actor resolves them anew, so a reused builder never keeps the last actor's answer.
 */
final class Gate
{
    private bool $hidden = false;

    /** @var list<string> */
    private array $required = [];

    /** Whether the actor of the last `authorize()` holds every required permission. */
    private ?bool $allowed = null;

    private bool $conditional = false;

    public function visibleIf(bool $visible): void
    {
        $this->hidden = $this->hidden || ! $visible;
        $this->conditional = true;
    }

    public function require(string $permission): void
    {
        $this->required[] = $permission;
        $this->allowed = null;
    }

    /** Some actor may not see the entry: a `can()` or `visibleIf()` was declared. */
    public function isConditional(): bool
    {
        return $this->conditional || $this->required !== [];
    }

    public function authorize(Permissions $permissions): void
    {
        $allowed = true;
        foreach ($this->required as $permission) {
            $allowed = $allowed && $permissions->allows($permission);
        }
        $this->allowed = $allowed;
    }

    /**
     * Whether the entry is sent.
     *
     * @throws UnresolvedPermission while a permission is unresolved on an entry not hidden
     */
    public function check(): bool
    {
        if ($this->hidden) {
            return false;
        }
        if ($this->required !== [] && $this->allowed === null) {
            throw new UnresolvedPermission($this->required[0]);
        }

        return $this->allowed ?? true;
    }

    /**
     * The first permission the entry requires, or `null` (D248 `describe-page`).
     *
     * @internal
     */
    public function ability(): ?string
    {
        return $this->required[0] ?? null;
    }

    public function isVisible(): bool
    {
        return ! $this->hidden && ($this->required === [] || $this->allowed === true);
    }
}
