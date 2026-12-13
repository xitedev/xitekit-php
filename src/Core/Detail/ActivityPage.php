<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Detail;

use InvalidArgumentException;
use JsonSerializable;
use Xite\Xitekit\Core\Access\HeldPermissions;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Lint\Lint;
use Xite\Xitekit\Core\Table\QueryString;
use Xite\Xitekit\Core\Table\TableQuery;

/**
 * The answer to an activity block's `url` (`$defs/activityPage`): up to 100 older entries and
 * the cursor of the next page, null at the end. Entries are gated like the block's; call
 * `authorize()` before serializing entries with `can()` gates.
 */
final class ActivityPage implements JsonSerializable
{
    /** @param list<ActivityEntry> $entries */
    private function __construct(private array $entries, public readonly ?string $cursor) {}

    /**
     * @param  iterable<ActivityEntry>  $entries
     *
     * @throws InvalidArgumentException
     */
    public static function of(iterable $entries, ?string $cursor): self
    {
        if ($cursor !== null && ! ActivityEntry::isCursor($cursor)) {
            throw new InvalidArgumentException('activity page cursor is not 1 to 512 characters of [A-Za-z0-9._~-]');
        }
        $list = [];
        foreach ($entries as $entry) {
            $list[] = (static fn (ActivityEntry $entry): ActivityEntry => clone $entry)($entry);
        }

        return new self($list, $cursor);
    }

    /** The last page: no entries, no cursor. */
    public static function end(): self
    {
        return new self([], null);
    }

    /**
     * The `cursor` query parameter of a request for older entries, when it is well formed.
     */
    public static function cursorOf(string $query): ?string
    {
        foreach (QueryString::pairs($query, TableQuery::MAX_QUERY_PAIRS) as [$name, $value]) {
            if ($name === 'cursor') {
                return ActivityEntry::isCursor($value) ? $value : null;
            }
        }

        return null;
    }

    /** @param  Permissions|\Closure(string): bool|iterable<string>  $permissions */
    public function authorize(Permissions|\Closure|iterable $permissions): self
    {
        $permissions = HeldPermissions::of($permissions);
        foreach ($this->entries as $entry) {
            $entry->gate()->authorize($permissions);
        }

        return $this;
    }

    /**
     * @return array{items: list<array<string, string>>, cursor: string|null}
     *
     * @throws InvalidPayload with more than 100 visible entries
     * @throws UnresolvedPermission
     */
    public function toArray(): array
    {
        $items = ActivityEntry::sent($this->entries);
        if (count($items) > ActivityBlock::MAX_ENTRIES) {
            throw new InvalidPayload('activity page has '.count($items).' entries, at most '.ActivityBlock::MAX_ENTRIES);
        }
        $payload = ['items' => $items, 'cursor' => $this->cursor];
        $problems = Lint::problems('detail#/$defs/activityPage', CanonicalJson::decode(CanonicalJson::encode($payload)));
        if ($problems !== []) {
            throw new InvalidPayload("activity page: {$problems[0]}");
        }

        return $payload;
    }

    /** @return array{items: list<array<string, string>>, cursor: string|null} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function __clone()
    {
        $this->entries = array_map(static fn (ActivityEntry $entry): ActivityEntry => clone $entry, $this->entries);
    }
}
