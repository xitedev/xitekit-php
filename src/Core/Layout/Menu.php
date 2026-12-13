<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

use InvalidArgumentException;
use JsonSerializable;
use Xite\Xitekit\Core\Access\HeldPermissions;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Lint\Lint;

/**
 * The main menu (`menu.schema.json`, D30): items, groups and dividers. Entries gated with
 * `can()` / `visibleIf()` are left out, and so is a group left without a visible item; call
 * `authorize()` before serializing a menu with `can()` gates. `activate()` and
 * `activatePrefix()` mark the entry of the current page.
 */
final class Menu implements JsonSerializable
{
    /** @var list<MenuEntry> */
    private array $entries = [];

    public static function make(): self
    {
        return new self;
    }

    public function entry(MenuEntry ...$entries): self
    {
        foreach ($entries as $entry) {
            $this->entries[] = clone $entry;
        }

        return $this;
    }

    /**
     * The stored entries, for marking and inspection; change them only through this builder.
     *
     * @internal
     *
     * @return list<MenuEntry>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /** Mark the item whose `href` is exactly `$path` (and the groups and items above it). */
    public function activate(string $path): self
    {
        self::mark($this->entries, static fn (MenuItem $item): bool => $item->href === $path);

        return $this;
    }

    /**
     * Mark the visible item whose section (its `href` path) holds `$path` most narrowly:
     * `/admin/items/12/edit` activates `/admin/items`, not `/admin`.
     */
    public function activatePrefix(string $path): self
    {
        $path = self::sectionOf($path) ?? '';
        $best = self::best($this->entries, $path);
        self::mark($this->entries, static function (MenuItem $item) use ($best, $path): bool {
            $section = self::sectionOf($item->href);

            return $best !== null && ! $item->isHidden() && $section !== null && strlen($section) === $best && self::inSection($path, $section);
        });

        return $this;
    }

    /**
     * Resolve every `can()` gate for this actor; call it again for another actor.
     *
     * @param  Permissions|\Closure(string): bool|iterable<string>  $permissions
     */
    public function authorize(Permissions|\Closure|iterable $permissions): self
    {
        $permissions = HeldPermissions::of($permissions);
        foreach ($this->entries as $entry) {
            $entry->authorize($permissions);
        }

        return $this;
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws InvalidPayload
     * @throws UnresolvedPermission
     */
    public function toArray(): array
    {
        try {
            $payload = MenuEntry::sent($this->entries);
        } catch (InvalidArgumentException $error) {
            throw new InvalidPayload("menu: {$error->getMessage()}", 0, $error);
        }
        $problems = Lint::problems('menu', CanonicalJson::decode(CanonicalJson::encode($payload)));
        if ($problems !== []) {
            throw new InvalidPayload("menu: {$problems[0]}");
        }

        return $payload;
    }

    /** @return list<array<string, mixed>> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function __clone()
    {
        $this->entries = array_map(static fn (MenuEntry $entry): MenuEntry => clone $entry, $this->entries);
    }

    /**
     * @param  list<MenuEntry>  $entries
     * @param  \Closure(MenuItem): bool  $hit
     */
    private static function mark(array $entries, \Closure $hit): bool
    {
        $any = false;
        foreach ($entries as $entry) {
            if ($entry->isHidden()) {
                if ($entry instanceof MenuItem || $entry instanceof MenuGroup) {
                    $entry->mark(false);
                }

                continue;
            }
            if ($entry instanceof MenuItem) {
                $child = $entry->children() !== [] && self::mark($entry->children(), $hit);
                $active = $hit($entry) || $child;
                $entry->mark($active);
                $any = $any || $active;
            } elseif ($entry instanceof MenuGroup) {
                $active = self::mark($entry->children(), $hit);
                $entry->mark($active);
                $any = $any || $active;
            }
        }

        return $any;
    }

    /** @param list<MenuEntry> $entries */
    private static function best(array $entries, string $path): ?int
    {
        $best = null;
        foreach ($entries as $entry) {
            if ($entry->isHidden()) {
                continue;
            }
            $length = null;
            if ($entry instanceof MenuItem) {
                $section = self::sectionOf($entry->href);
                $own = $section !== null && self::inSection($path, $section) ? strlen($section) : null;
                $length = max($own, self::best($entry->children(), $path));
            } elseif ($entry instanceof MenuGroup) {
                $length = self::best($entry->children(), $path);
            }
            if ($length !== null && ($best === null || $length > $best)) {
                $best = $length;
            }
        }

        return $best;
    }

    private static function sectionOf(string $href): ?string
    {
        $end = strcspn($href, '?#');
        $path = substr($href, 0, $end);
        if (! str_starts_with($path, '/') || str_starts_with($path, '//') || str_starts_with($path, '/\\')) {
            return null;
        }
        $trimmed = rtrim($path, '/');

        return $trimmed === '' ? '/' : $trimmed;
    }

    private static function inSection(string $path, string $section): bool
    {
        return $path === $section || ($section !== '/' && str_starts_with($path, $section) && ($path[strlen($section)] ?? '') === '/');
    }
}
