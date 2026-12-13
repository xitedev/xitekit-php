<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Detail;

use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Dashboard\Widget;

/**
 * The record's history (`$defs/activityBlock`): newest entries first, at most 100. Without
 * `older()` the first 100 visible entries are sent; with it, at most 100 visible entries and a
 * cursor the client sends to the `url` for an `ActivityPage` of older ones. Left out when the
 * actor may see no entry.
 */
final class ActivityBlock extends DetailBlock
{
    public const int MAX_ENTRIES = 100;

    /** @var list<ActivityEntry> */
    private array $entries = [];

    private ?string $href = null;

    private ?string $url = null;

    private ?string $cursor = null;

    /** @throws InvalidArgumentException */
    public static function make(string $id): self
    {
        return new self(Check::identifier($id, 'activity block id'));
    }

    public function title(string $title): self
    {
        $this->setTitle($title);

        return $this;
    }

    public function entry(ActivityEntry ...$entries): self
    {
        array_push($this->entries, ...array_map(static fn (ActivityEntry $entry): ActivityEntry => clone $entry, array_values($entries)));

        return $this;
    }

    /** A same-origin link to the full history. */
    public function href(string $href): self
    {
        $this->href = Check::localHref($href);

        return $this;
    }

    /**
     * Older entries are paged from `$url` (a path under `/_xk/`) starting at `$cursor`; bind the
     * cursor to the record and the session, and check access again on every page.
     */
    public function older(string $url, string $cursor): self
    {
        if (! Widget::isUrl($url)) {
            throw new InvalidArgumentException("activity block `{$this->id}` url `{$url}` must be a path under /_xk/ of plain segments (no `.` or `..`, `%`, `\\`, query or fragment)");
        }
        if (! ActivityEntry::isCursor($cursor)) {
            throw new InvalidArgumentException("activity block `{$this->id}`: the cursor is not 1 to 512 characters of [A-Za-z0-9._~-]");
        }
        $this->url = $url;
        $this->cursor = $cursor;

        return $this;
    }

    public function authorize(Permissions $permissions): void
    {
        parent::authorize($permissions);
        foreach ($this->entries as $entry) {
            $entry->gate()->authorize($permissions);
        }
    }

    public function __clone()
    {
        parent::__clone();
        $this->entries = array_map(static fn (ActivityEntry $entry): ActivityEntry => clone $entry, $this->entries);
    }

    protected function type(): string
    {
        return 'activity';
    }

    protected function body(): ?array
    {
        $entries = ActivityEntry::sent($this->entries);
        if ($this->url === null) {
            $entries = array_slice($entries, 0, self::MAX_ENTRIES);
        } elseif (count($entries) > self::MAX_ENTRIES) {
            throw new InvalidArgumentException("activity block `{$this->id}` sends ".count($entries).' entries with a cursor, at most '.self::MAX_ENTRIES);
        }
        if ($entries === []) {
            return null;
        }

        return ['items' => $entries, 'href' => $this->href, 'url' => $this->url, 'cursor' => $this->cursor];
    }
}
