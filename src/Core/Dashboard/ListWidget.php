<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Dashboard;

use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Check;

/**
 * A `list` widget (D119): a short flat list of labelled rows in the page or loaded from a URL.
 * No nested lists, row commands or selection.
 */
final class ListWidget extends Widget
{
    /** Most rows a list sends. */
    public const int MAX_ITEMS = 50;

    private string $title;

    private ?string $icon = null;

    private ?int $refreshMs = null;

    /**
     * @internal use `Widget::list()` or `lazyList()`
     *
     * @param  list<ListItem>|null  $items
     */
    public function __construct(string $id, string $title, private ?array $items, private readonly ?string $url)
    {
        parent::__construct($id);
        self::oneSource($items, $url);
        $this->title = Check::text($title, ListItem::MAX_LABEL, "list `{$id}` title");
    }

    public function icon(string $icon): self
    {
        $this->icon = Check::icon($icon);

        return $this;
    }

    /** Reload a lazy list every `$ms` milliseconds while the page is visible (D110). */
    public function refreshMs(int $ms): self
    {
        if ($this->url === null) {
            throw new InvalidArgumentException("list `{$this->id}`: refreshMs is only on a lazy list (D110)");
        }
        $this->refreshMs = self::refresh($ms);

        return $this;
    }

    public function authorize(Permissions $permissions): void
    {
        parent::authorize($permissions);
        foreach ($this->items ?? [] as $item) {
            $item->gate()->authorize($permissions);
        }
    }

    /**
     * The rows this actor gets.
     *
     * @internal
     *
     * @param  list<ListItem>  $items
     * @return list<array<string, mixed>>
     *
     * @throws InvalidArgumentException over `MAX_ITEMS` rows
     */
    public static function sentItems(array $items): array
    {
        $sent = [];
        foreach ($items as $item) {
            if ($item->gate()->check()) {
                $sent[] = $item->toWire();
            }
        }
        if (count($sent) > self::MAX_ITEMS) {
            throw new InvalidArgumentException('a list has at most '.self::MAX_ITEMS.' rows, not '.count($sent));
        }

        return $sent;
    }

    public function __clone()
    {
        parent::__clone();
        if ($this->items !== null) {
            $this->items = array_map(static fn (ListItem $item): ListItem => clone $item, $this->items);
        }
    }

    protected function type(): string
    {
        return 'list';
    }

    protected function body(): array
    {
        return self::compact([
            'title' => $this->title,
            'icon' => $this->icon,
            'items' => $this->items === null ? null : self::sentItems($this->items),
            'url' => $this->url,
            'refreshMs' => $this->refreshMs,
        ]);
    }
}
