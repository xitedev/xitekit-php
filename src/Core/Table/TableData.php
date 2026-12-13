<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use JsonSerializable;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Lint\Lint;
use Xite\Xitekit\Core\Validate;

/**
 * One page of a table (`table-data.schema.json`): rows, meta, and the related records a
 * plain-JSON client asked for (D120). Send it only through {@see Table::visibleData()}, which
 * the page and widget builders apply.
 */
final class TableData implements JsonSerializable
{
    /** @var array<string, array<string, Included>>|null by name, then by `String(row key)` */
    public private(set) ?array $included = null;

    public private(set) ?Selection $selection = null;

    /** Set by {@see Table::visibleData()}: only narrowed data is ever serialized. */
    private bool $narrowed = false;

    /** @param list<Row> $rows */
    private function __construct(public private(set) array $rows, public private(set) TableMeta $meta) {}

    /** @param list<Row> $rows */
    public static function of(array $rows, TableMeta $meta): self
    {
        return new self($rows, $meta);
    }

    /** `meta.selection`: the actor's selection of this table. */
    public function selection(Selection $selection): self
    {
        $this->selection = $selection;

        return $this;
    }

    /**
     * The related records of `$name` for the page's rows (D120): one entry per row key. Call it
     * for every name {@see TableQuery::$includes} applied and no other.
     *
     * @param  iterable<array{int|string|Key, mixed}>  $entries  pairs of row key and entry
     */
    public function include(string $name, iterable $entries): self
    {
        $byKey = [];
        foreach ($entries as [$key, $entry]) {
            if (! $entry instanceof Included) {
                throw new \InvalidArgumentException("included `{$name}`: an entry is an Included");
            }
            $byKey[(string) ($key instanceof Key ? $key->value : $key)] = $entry;
        }
        $this->included ??= [];
        $this->included[$name] = $byKey;

        return $this;
    }

    /**
     * @internal what {@see Table::visibleData()} keeps
     *
     * @param  list<Row>  $rows
     * @param  array<string, array<string, Included>>|null  $included
     */
    public function narrowed(array $rows, TableMeta $meta, ?array $included): self
    {
        $data = clone $this;
        $data->rows = $rows;
        $data->meta = $meta;
        $data->included = $included === [] ? null : $included;
        $data->narrowed = true;

        return $data;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidPayload when the page breaks the spec, or was not narrowed for the actor
     *                        by {@see Table::visibleData()}
     */
    public function toArray(): array
    {
        if (! $this->narrowed) {
            throw new InvalidPayload('table data is sent only through Table::visibleData()');
        }
        $meta = $this->meta->toArray();
        if ($this->selection !== null) {
            $meta['selection'] = $this->selection->toArray();
        }
        $wire = [
            'rows' => array_map(static fn (Row $row): array => $row->toArray(), $this->rows),
            'meta' => $meta,
        ];
        if ($this->included !== null) {
            if ($this->included === [] || count($this->included) > TableInclude::MAX) {
                throw new InvalidPayload('table data: `included` has 1 to '.TableInclude::MAX.' names');
            }
            $included = [];
            foreach ($this->included as $name => $entries) {
                if (! Validate::name((string) $name)) {
                    throw new InvalidPayload('table data: an included name is not a name');
                }
                $included[$name] = [];
                foreach ($entries as $key => $entry) {
                    $included[$name][(string) $key] = $entry->toArray();
                }
                $included[$name] = (object) $included[$name];
            }
            $wire['included'] = (object) $included;
        }
        $problems = Lint::problems('table-data', CanonicalJson::decode(CanonicalJson::encode($wire)));
        if ($problems !== []) {
            throw new InvalidPayload('table data: '.$problems[0]);
        }

        return $wire;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
