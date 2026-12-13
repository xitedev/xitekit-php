<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Notifications;

use InvalidArgumentException;
use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\Badge;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Layout\Menu;
use Xite\Xitekit\Core\Layout\MenuEntry;
use Xite\Xitekit\Core\Layout\MenuGroup;
use Xite\Xitekit\Core\Layout\MenuItem;
use Xite\Xitekit\Core\Lint\Lint;
use Xite\Xitekit\Core\Table\QueryString;

/**
 * The answer of `GET /_xk/notifications?page=` (§8.9, D75, D156), sent with
 * `Cache-Control: no-store`. Live menu badges must be limited to the actor's own menu with
 * {@see self::forMenu()} before the page is sent, so an answer never names an entry the actor
 * may not see.
 */
final class NotificationsPage
{
    public const int MAX_MENU_BADGES = 200;

    public const int MAX_PAGE = 4_294_967_295;

    /** @var list<Notification> */
    private array $items = [];

    private ?bool $hasMore = null;

    /** @var array<string, Badge|null>|null */
    private ?array $menuBadges = null;

    private bool $limited = false;

    private function __construct(private readonly int $unreadCount) {}

    public static function make(int $unreadCount): self
    {
        if ($unreadCount < 0) {
            throw new InvalidArgumentException('unreadCount is not negative');
        }

        return new self($unreadCount);
    }

    public function item(Notification ...$items): self
    {
        foreach ($items as $item) {
            $this->items[] = clone $item;
        }

        return $this;
    }

    public function hasMore(bool $hasMore): self
    {
        $this->hasMore = $hasMore;

        return $this;
    }

    /** A live badge for menu entry `$id`; null removes the badge the page was built with. */
    public function menuBadge(string $id, ?Badge $badge): self
    {
        $this->menuBadges ??= [];
        $this->menuBadges[Check::identifier($id, 'menu badge id')] = $badge;
        $this->limited = false;

        return $this;
    }

    /**
     * D75: keep only the badges of items and groups `$menu` (the actor's menu, authorized)
     * sends, at any depth.
     */
    public function forMenu(Menu $menu): self
    {
        if ($this->menuBadges !== null) {
            $shown = [];
            self::shownIds($menu->entries(), $shown);
            $this->menuBadges = array_filter(
                $this->menuBadges,
                static fn (string $id): bool => isset($shown[$id]),
                ARRAY_FILTER_USE_KEY,
            );
        }
        $this->limited = true;

        return $this;
    }

    /**
     * D156: the page the raw `$query` asks for; 1 without `page`; null (answer a bare 400) for
     * `0`, a leading zero, a sign, a non-digit, an empty or a repeated `page`. A number past
     * {@see self::MAX_PAGE} reads as MAX_PAGE, a page past the end, so `($page - 1) * $size`
     * stays an integer.
     */
    public static function pageOf(string $query): ?int
    {
        $pages = [];
        foreach (QueryString::pairs($query) as [$name, $value]) {
            if ($name === 'page') {
                $pages[] = $value;
            }
        }
        if ($pages === []) {
            return 1;
        }
        if (count($pages) > 1 || preg_match('/^[1-9][0-9]*$/D', $pages[0]) !== 1) {
            return null;
        }

        return strlen($pages[0]) > 10 ? self::MAX_PAGE : min((int) $pages[0], self::MAX_PAGE);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidPayload
     */
    public function toArray(): array
    {
        if ($this->menuBadges !== null && ! $this->limited) {
            throw new InvalidPayload('notifications: menuBadges must be limited to the actor\'s menu first (forMenu, D75)');
        }
        if ($this->menuBadges !== null && count($this->menuBadges) > self::MAX_MENU_BADGES) {
            throw new InvalidPayload('notifications: menuBadges has more than '.self::MAX_MENU_BADGES.' entries');
        }
        $wire = [
            'items' => array_map(static fn (Notification $item): array => $item->toArray(), $this->items),
            'unreadCount' => $this->unreadCount,
        ];
        if ($this->hasMore !== null) {
            $wire['hasMore'] = $this->hasMore;
        }
        if ($this->menuBadges !== null) {
            $badges = [];
            foreach ($this->menuBadges as $id => $badge) {
                $badges[(string) $id] = $badge?->toArray();
            }
            $wire['menuBadges'] = (object) $badges;
        }
        $problems = Lint::problems('notifications', CanonicalJson::decode(CanonicalJson::encode($wire)));
        if ($problems !== []) {
            throw new InvalidPayload("notifications: {$problems[0]}");
        }

        return $wire;
    }

    /**
     * @param  list<MenuEntry>  $entries
     * @param  array<string, true>  $shown
     */
    private static function shownIds(array $entries, array &$shown): void
    {
        foreach ($entries as $entry) {
            try {
                if (! $entry->isSent()) {
                    continue;
                }
            } catch (UnresolvedPermission) {
                continue;
            }
            if ($entry instanceof MenuItem) {
                $shown[$entry->id] = true;
                self::shownIds($entry->children(), $shown);
            } elseif ($entry instanceof MenuGroup) {
                $shown[$entry->id] = true;
                self::shownIds($entry->children(), $shown);
            }
        }
    }
}
