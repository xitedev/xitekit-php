<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Gated;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Access\UnresolvedPermission;

/**
 * An entry of the main menu (`menu.schema.json#/$defs/entry`): an item, a group or a divider.
 * Gate it with `can()` / `visibleIf()`; a group with no visible item is left out.
 */
abstract class MenuEntry
{
    use Gated;

    protected function __construct(public readonly string $id) {}

    /** @internal */
    public function authorize(Permissions $permissions): void
    {
        $this->gate()->authorize($permissions);
    }

    /**
     * Whether this actor is sent the entry.
     *
     * @internal
     *
     * @throws UnresolvedPermission
     */
    public function isSent(): bool
    {
        return $this->gate()->check();
    }

    /**
     * Hidden for certain: an unresolved gate counts as shown (so marking never throws).
     *
     * @internal
     */
    public function isHidden(): bool
    {
        try {
            return ! $this->gate()->check();
        } catch (UnresolvedPermission) {
            return false;
        }
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    abstract public function toWire(): array;

    public function __clone()
    {
        if ($this->gate !== null) {
            $this->gate = clone $this->gate;
        }
    }

    /**
     * The entries this actor is sent.
     *
     * @internal
     *
     * @param  list<MenuEntry>  $entries
     * @return list<array<string, mixed>>
     */
    public static function sent(array $entries): array
    {
        $sent = [];
        foreach ($entries as $entry) {
            if ($entry->isSent()) {
                $sent[] = $entry->toWire();
            }
        }

        return $sent;
    }

    /**
     * @param  list<MenuEntry>  $entries
     * @return list<MenuEntry>
     */
    protected static function copies(array $entries): array
    {
        return array_map(static fn (MenuEntry $entry): MenuEntry => clone $entry, $entries);
    }
}
