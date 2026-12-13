<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Gated;
use Xite\Xitekit\Core\Badge;
use Xite\Xitekit\Core\Check;

/** A same-origin link of the user menu (`$defs/userMenuItem`, D86). */
final class UserMenuItem
{
    use Gated;

    private ?string $icon = null;

    private ?Badge $badge = null;

    private ?bool $active = null;

    private function __construct(public readonly string $id, public readonly string $title, public readonly string $href) {}

    /** @throws InvalidArgumentException */
    public static function make(string $id, string $title, string $href): self
    {
        return new self(Check::identifier($id, 'user menu item id'), Check::plainText($title, "user menu item `{$id}` title"), Check::localHref($href));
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

    public function active(bool $active): self
    {
        $this->active = $active;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->active === true;
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     */
    public function toWire(): array
    {
        return array_filter([
            'type' => 'item',
            'id' => $this->id,
            'title' => $this->title,
            'href' => $this->href,
            'icon' => $this->icon,
            'badge' => $this->badge?->toArray(),
            'active' => $this->active,
        ], static fn (mixed $value): bool => $value !== null);
    }

    public function __clone()
    {
        if ($this->gate !== null) {
            $this->gate = clone $this->gate;
        }
    }
}
