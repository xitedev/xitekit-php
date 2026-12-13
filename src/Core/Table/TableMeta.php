<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;
use JsonSerializable;
use stdClass;
use Xite\Xitekit\Core\Number;
use Xite\Xitekit\Core\Validate;

/**
 * `table-data.schema.json#/$defs/meta`: paging, the applied sort, search and filters, and the
 * parameters not applied. Build it with {@see TableQuery::meta()} so `included` can be checked
 * against the includes the query applied (D120).
 */
final class TableMeta implements JsonSerializable
{
    public private(set) int $page;

    public private(set) int $perPage;

    public private(set) int $total;

    public private(set) int $lastPage;

    public private(set) string $sort = '';

    public private(set) SearchState $search;

    /** @var array<string, string|bool|int|list<string|bool|int>|array{from?: string|int, to?: string|int}> */
    public private(set) array $filters = [];

    /** @var list<IgnoredParam> */
    public private(set) array $ignored = [];

    /** @var list<string>|null the includes the query applied; null when not built by a query */
    public private(set) ?array $appliedIncludes = null;

    private function __construct(int $page, int $perPage, int $total)
    {
        $safe = static fn (int $value): int => max(0, min($value, Number::MAX_SAFE_INTEGER));
        $this->perPage = max(1, $safe($perPage));
        $this->page = max(1, $safe($page));
        $this->total = $safe($total);
        $this->lastPage = max(1, intdiv($this->total + $this->perPage - 1, $this->perPage));
        $this->search = new SearchState;
    }

    /** Page `$page` of `$total` rows, `$perPage` a page (clamped to the schema's bounds). */
    public static function paginate(int $page, int $perPage, int $total): self
    {
        return new self($page, $perPage, $total);
    }

    /** @throws InvalidArgumentException for a value that is neither empty nor a sort expression */
    public function sort(string $sort): self
    {
        if ($sort !== '' && ! Validate::sortExpression($sort)) {
            throw new InvalidArgumentException('meta sort `'.addcslashes($sort, "\0..\37\\").'` is not a sort expression');
        }
        $this->sort = $sort;

        return $this;
    }

    public function search(SearchState $search): self
    {
        foreach (array_keys($search->fields) as $key) {
            if (! Validate::path((string) $key)) {
                throw new InvalidArgumentException('meta search key `'.addcslashes((string) $key, "\0..\37\\").'` is not a key');
            }
        }
        $this->search = $search;

        return $this;
    }

    /** @param array<string, string|bool|int|list<string|bool|int>|array{from?: string|int, to?: string|int}> $filters */
    public function filters(array $filters): self
    {
        foreach (array_keys($filters) as $name) {
            if (! Validate::name((string) $name)) {
                throw new InvalidArgumentException('meta filter `'.addcslashes((string) $name, "\0..\37\\").'` is not a name');
            }
        }
        $this->filters = $filters;

        return $this;
    }

    /** @param list<IgnoredParam> $ignored */
    public function ignored(array $ignored): self
    {
        $this->ignored = $ignored;

        return $this;
    }

    /**
     * @internal set by {@see TableQuery::meta()} and {@see Table::visibleData()}
     *
     * @param  list<string>|null  $names
     */
    public function withAppliedIncludes(?array $names): self
    {
        $this->appliedIncludes = $names;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $filters = $this->filters;
        ksort($filters, SORT_STRING);

        return [
            'page' => $this->page,
            'perPage' => $this->perPage,
            'total' => $this->total,
            'lastPage' => $this->lastPage,
            'sort' => $this->sort,
            'search' => $this->search->toArray(),
            'filters' => $filters === [] ? new stdClass : $filters,
            'ignored' => array_map(static fn (IgnoredParam $ignored): array => $ignored->toArray(), $this->ignored),
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
