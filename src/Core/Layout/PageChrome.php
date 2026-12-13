<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

use JsonSerializable;
use Xite\Xitekit\Core\Access\HeldPermissions;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\Breadcrumb;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\InvalidPayload;

/**
 * The page's own chrome (`layout.schema.json#/$defs/page`): breadcrumbs, the back link (`null`
 * when there is none) and a tab bar of 2 to 12 visible same-origin tabs (D85); with fewer than
 * two visible tabs the bar is left out.
 */
final class PageChrome implements JsonSerializable
{
    public const int MAX_TABS = 12;

    /** @var list<Breadcrumb> */
    private array $breadcrumbs = [];

    private ?string $back = null;

    /** @var list<PageTab> */
    private array $tabs = [];

    public static function make(): self
    {
        return new self;
    }

    public function breadcrumbs(Breadcrumb ...$breadcrumbs): self
    {
        $this->breadcrumbs = array_values($breadcrumbs);

        return $this;
    }

    public function back(?string $href): self
    {
        $this->back = $href === null ? null : Check::localHref($href);

        return $this;
    }

    public function tab(PageTab ...$tabs): self
    {
        foreach ($tabs as $tab) {
            $this->tabs[] = clone $tab;
        }

        return $this;
    }

    /** @param  Permissions|\Closure(string): bool|iterable<string>  $permissions */
    public function authorize(Permissions|\Closure|iterable $permissions): self
    {
        $permissions = HeldPermissions::of($permissions);
        foreach ($this->tabs as $tab) {
            $tab->gate()->authorize($permissions);
        }

        return $this;
    }

    /**
     * @return array{breadcrumbs: list<array<string, string>>, back: array{href: string}|null, tabs?: list<array<string, mixed>>}
     *
     * @throws InvalidPayload
     * @throws UnresolvedPermission
     */
    public function toArray(): array
    {
        $wire = [
            'breadcrumbs' => array_map(static fn (Breadcrumb $crumb): array => $crumb->toArray(), $this->breadcrumbs),
            'back' => $this->back === null ? null : ['href' => $this->back],
        ];
        $tabs = [];
        $ids = [];
        $active = 0;
        foreach ($this->tabs as $tab) {
            if (! $tab->gate()->check()) {
                continue;
            }
            if (isset($ids[$tab->id])) {
                throw new InvalidPayload("page tabs: duplicate id `{$tab->id}`");
            }
            $ids[$tab->id] = true;
            $active += $tab->isActive() ? 1 : 0;
            $tabs[] = $tab->toWire();
        }
        if (count($tabs) > self::MAX_TABS) {
            throw new InvalidPayload('page tabs: '.count($tabs).' sent, at most '.self::MAX_TABS.' (D85)');
        }
        if ($active > 1) {
            throw new InvalidPayload('page tabs: more than one entry is `active`');
        }
        if (count($tabs) >= 2) {
            $wire['tabs'] = $tabs;
        }

        return $wire;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function __clone()
    {
        $this->tabs = array_map(static fn (PageTab $tab): PageTab => clone $tab, $this->tabs);
    }
}
