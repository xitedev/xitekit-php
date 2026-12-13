<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Badge;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Core\Target;
use Xite\Xitekit\Core\Validate;

/**
 * A link of the main menu (`$defs/item`). Its `href` is a same-origin path unless the item is
 * marked `external()` (then any safe `href`, followed with `get`).
 */
final class MenuItem extends MenuEntry
{
    private ?string $icon = null;

    private ?bool $external = null;

    private ?MenuMethod $method = null;

    private Target|false|null $target = false;

    private ?Badge $badge = null;

    private ?bool $active = null;

    /** @var list<MenuEntry>|null */
    private ?array $children = null;

    private function __construct(string $id, public readonly string $title, public readonly string $href)
    {
        parent::__construct($id);
    }

    /** @throws InvalidArgumentException */
    public static function make(string $id, string $title, string $href): self
    {
        if (! Validate::plainText($title)) {
            throw new InvalidArgumentException("menu item `{$id}` title is at most 4000 characters of UTF-8 text");
        }
        if (! Href::isHref($href)) {
            throw new InvalidArgumentException("menu item `{$id}`: `{$href}` is not a safe href");
        }

        return new self(Check::identifier($id, 'menu item id'), $title, $href);
    }

    public function icon(string $icon): self
    {
        $this->icon = Check::icon($icon);

        return $this;
    }

    /** Links out of the app; an external item is followed with `get`. */
    public function external(bool $external = true): self
    {
        $this->external = $external;

        return $this;
    }

    public function method(MenuMethod $method): self
    {
        $this->method = $method;

        return $this;
    }

    /** `null` sends `target: null` (the renderer's default). */
    public function target(?Target $target): self
    {
        $this->target = $target;

        return $this;
    }

    public function badge(Badge $badge): self
    {
        $this->badge = $badge;

        return $this;
    }

    public function active(bool $active): self
    {
        $this->active = $active;

        return $this;
    }

    public function child(MenuEntry ...$children): self
    {
        $this->children = [...$this->children ?? [], ...self::copies(array_values($children))];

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
        return $this->children ?? [];
    }

    public function isActive(): ?bool
    {
        return $this->active;
    }

    /** Why the item breaks the spec, if it does. */
    public function problem(): ?string
    {
        if ($this->external === true) {
            return $this->method === MenuMethod::Post ? "menu item `{$this->id}`: an external item is followed with `get`" : null;
        }

        return Href::isLocal($this->href) ? null : "menu item `{$this->id}`: `href` `{$this->href}` is not a same-origin target; mark the item `external` to link out";
    }

    public function authorize(Permissions $permissions): void
    {
        parent::authorize($permissions);
        foreach ($this->children ?? [] as $child) {
            $child->authorize($permissions);
        }
    }

    public function toWire(): array
    {
        $problem = $this->problem();
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }
        $wire = array_filter([
            'type' => 'item',
            'id' => $this->id,
            'title' => $this->title,
            'icon' => $this->icon,
            'href' => $this->href,
            'external' => $this->external,
            'method' => $this->method?->value,
            'badge' => $this->badge?->toArray(),
            'active' => $this->active,
            'children' => $this->children === null ? null : self::sent($this->children),
        ], static fn (mixed $value): bool => $value !== null);
        if ($this->target !== false) {
            $wire['target'] = $this->target?->value;
        }

        return $wire;
    }

    public function __clone()
    {
        parent::__clone();
        if ($this->children !== null) {
            $this->children = self::copies($this->children);
        }
    }

    /** @internal */
    public function mark(?bool $active): void
    {
        $this->active = $active;
    }
}
