<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Badge;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Validate;

/** A titled group of menu entries (`$defs/group`); left out when no item in it is visible. */
final class MenuGroup extends MenuEntry
{
    private ?string $icon = null;

    private ?Badge $badge = null;

    private ?bool $active = null;

    private ?bool $collapsed = null;

    /** @var list<MenuEntry> */
    private array $children = [];

    private function __construct(string $id, public readonly string $title)
    {
        parent::__construct($id);
    }

    /** @throws InvalidArgumentException */
    public static function make(string $id, string $title): self
    {
        if (! Validate::plainText($title)) {
            throw new InvalidArgumentException("menu group `{$id}` title is at most 4000 characters of UTF-8 text");
        }

        return new self(Check::identifier($id, 'menu group id'), $title);
    }

    public function icon(string $icon): self
    {
        $this->icon = Check::icon($icon);

        return $this;
    }

    public function badge(Badge $badge): self
    {
        $this->badge = $badge;

        return $this;
    }

    public function collapsed(bool $collapsed): self
    {
        $this->collapsed = $collapsed;

        return $this;
    }

    public function active(bool $active): self
    {
        $this->active = $active;

        return $this;
    }

    public function entry(MenuEntry ...$entries): self
    {
        array_push($this->children, ...self::copies(array_values($entries)));

        return $this;
    }

    /**
     * The stored entries, for marking and inspection; change them only through this builder.
     *
     * @internal
     *
     * @return list<MenuEntry>
     */
    public function children(): array
    {
        return $this->children;
    }

    public function authorize(Permissions $permissions): void
    {
        parent::authorize($permissions);
        foreach ($this->children as $child) {
            $child->authorize($permissions);
        }
    }

    public function isSent(): bool
    {
        if (! parent::isSent()) {
            return false;
        }
        foreach ($this->children as $child) {
            if (! $child instanceof MenuDivider && $child->isSent()) {
                return true;
            }
        }

        return false;
    }

    public function toWire(): array
    {
        return array_filter([
            'type' => 'group',
            'id' => $this->id,
            'title' => $this->title,
            'icon' => $this->icon,
            'badge' => $this->badge?->toArray(),
            'active' => $this->active,
            'collapsed' => $this->collapsed,
            'children' => self::sent($this->children),
        ], static fn (mixed $value): bool => $value !== null);
    }

    public function __clone()
    {
        parent::__clone();
        $this->children = self::copies($this->children);
    }

    /** @internal */
    public function mark(?bool $active): void
    {
        $this->active = $active;
    }
}
