<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

use InvalidArgumentException;
use JsonSerializable;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Validate;

/**
 * The page shell (`layout.schema.json`): kind, toggles, brand and topbar. An `auth` layout has
 * no topbar, notifications or sidebar toggle, and only an `app` layout shows the brand version
 * (D89); `forAuth()` and `withKind()` drop what the other kind may not carry.
 */
final class Layout implements JsonSerializable
{
    private ?bool $showLocaleSwitcher = null;

    private ?bool $showNotifications = null;

    private ?bool $showThemeToggle = null;

    private ?bool $collapsibleSidebar = null;

    /** @var array{title: string, logo?: string, href?: string, version?: string}|null */
    private ?array $brand = null;

    /** @var list<TopbarItem>|null */
    private ?array $topbar = null;

    private function __construct(public readonly LayoutKind $kind) {}

    /** The shell of an app page, a public guest page or a sign-in page. */
    public static function of(LayoutKind $kind): self
    {
        return new self($kind);
    }

    /** The same layout for a sign-in page: no topbar, notifications, sidebar toggle or version. */
    public function forAuth(): self
    {
        return $this->withKind(LayoutKind::Auth);
    }

    public function withKind(LayoutKind $kind): self
    {
        $copy = new self($kind);
        $copy->showLocaleSwitcher = $this->showLocaleSwitcher;
        $copy->showThemeToggle = $this->showThemeToggle;
        $copy->brand = $this->brand;
        if ($kind !== LayoutKind::Auth) {
            $copy->showNotifications = $this->showNotifications;
            $copy->collapsibleSidebar = $this->collapsibleSidebar;
            $copy->topbar = $this->topbar === null ? null : array_map(static fn (TopbarItem $item): TopbarItem => clone $item, $this->topbar);
        }
        if ($kind !== LayoutKind::App && $copy->brand !== null) {
            unset($copy->brand['version']);
        }

        return $copy;
    }

    public function showLocaleSwitcher(bool $show): self
    {
        $this->showLocaleSwitcher = $show;

        return $this;
    }

    public function showNotifications(bool $show): self
    {
        $this->showNotifications = $show;

        return $this;
    }

    public function showThemeToggle(bool $show): self
    {
        $this->showThemeToggle = $show;

        return $this;
    }

    public function collapsibleSidebar(bool $collapsible): self
    {
        $this->collapsibleSidebar = $collapsible;

        return $this;
    }

    /** The brand: a title, its same-origin home link and an optional logo URL. */
    public function brand(string $title, ?string $href = null, ?string $logo = null): self
    {
        if (! Validate::plainText($title)) {
            throw new InvalidArgumentException('brand title is at most 4000 characters of UTF-8 text');
        }
        if ($logo !== null && ! Href::isHref($logo)) {
            throw new InvalidArgumentException("brand logo `{$logo}` is not a safe href");
        }
        $version = $this->brand['version'] ?? null;
        $this->brand = array_filter([
            'title' => $title,
            'logo' => $logo,
            'href' => $href === null ? null : Check::localHref($href),
            'version' => $version,
        ], static fn (?string $value): bool => $value !== null);

        return $this;
    }

    /** The app version under the brand (D89), app layouts only. */
    public function brandVersion(string $version): self
    {
        if ($this->brand === null) {
            throw new InvalidArgumentException('set the brand before its version');
        }
        if (preg_match('/^[0-9A-Za-z][0-9A-Za-z.+_-]{0,31}$/D', $version) !== 1) {
            throw new InvalidArgumentException("`{$version}` is not a brand version (D89)");
        }
        $this->brand['version'] = $version;

        return $this;
    }

    /**
     * A copy without `brand.version` (D89: shown only to a signed-in actor on an app page).
     *
     * @internal
     */
    public function withoutBrandVersion(): self
    {
        $layout = clone $this;
        if ($layout->brand !== null) {
            unset($layout->brand['version']);
        }

        return $layout;
    }

    public function topbarItem(TopbarItem ...$items): self
    {
        if ($items === []) {
            return $this;
        }
        $this->topbar = [...$this->topbar ?? [], ...array_map(static fn (TopbarItem $item): TopbarItem => clone $item, array_values($items))];

        return $this;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidPayload for a key the kind may not carry
     */
    public function toArray(): array
    {
        if ($this->kind !== LayoutKind::App && isset($this->brand['version'])) {
            throw new InvalidPayload("`brand.version` is only allowed with layout kind `app` (D89), not `{$this->kind->value}`");
        }
        if ($this->kind === LayoutKind::Auth) {
            foreach (['topbar' => $this->topbar, 'showNotifications' => $this->showNotifications, 'collapsibleSidebar' => $this->collapsibleSidebar] as $key => $set) {
                if ($set !== null) {
                    throw new InvalidPayload("`{$key}` is not allowed with layout kind `auth`; use `Layout::forAuth()`");
                }
            }
        }

        return array_filter([
            'kind' => $this->kind->value,
            'showLocaleSwitcher' => $this->showLocaleSwitcher,
            'showNotifications' => $this->showNotifications,
            'showThemeToggle' => $this->showThemeToggle,
            'collapsibleSidebar' => $this->collapsibleSidebar,
            'brand' => $this->brand,
            'topbar' => $this->topbar === null ? null : array_map(static fn (TopbarItem $item): array => $item->toArray(), $this->topbar),
        ], static fn (mixed $value): bool => $value !== null);
    }

    public function __clone()
    {
        if ($this->topbar !== null) {
            $this->topbar = array_map(static fn (TopbarItem $item): TopbarItem => clone $item, $this->topbar);
        }
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
