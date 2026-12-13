<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/**
 * What one row has under an `included` name (D120): a to-one record (or null when there is
 * none or it is outside the actor's scope), or the first 100 to-many records in scope, ordered
 * by key.
 */
final readonly class Included
{
    /** @param RelatedRow|list<RelatedRow>|null $value */
    private function __construct(public bool $many, public RelatedRow|array|null $value) {}

    public static function one(?RelatedRow $row): self
    {
        return new self(false, $row);
    }

    /**
     * Records of a to-many relation in the actor's scope: ordered by key (integers numerically
     * before strings, strings by UTF-16 code units), each `String(key)` once, the first 100.
     * Apply the relation's scope in the query before any limit, per parent row (D186).
     *
     * @param  iterable<RelatedRow>  $rows
     */
    public static function many(iterable $rows): self
    {
        $rows = [...$rows];
        usort($rows, static fn (RelatedRow $a, RelatedRow $b): int => self::compare($a->key->value, $b->key->value));
        $seen = [];
        $kept = [];
        foreach ($rows as $row) {
            $text = (string) $row->key->value;
            if (! isset($seen[$text])) {
                $seen[$text] = true;
                $kept[] = $row;
            }
        }

        return new self(true, array_slice($kept, 0, TableInclude::MAX_INCLUDED));
    }

    /** D120 item 3: integers numerically before strings, strings by UTF-16 code units. */
    public static function compare(int|string $a, int|string $b): int
    {
        if (is_int($a) || is_int($b)) {
            return is_int($a) && is_int($b) ? $a <=> $b : (is_int($a) ? -1 : 1);
        }

        return strcmp((string) mb_convert_encoding($a, 'UTF-16BE', 'UTF-8'), (string) mb_convert_encoding($b, 'UTF-16BE', 'UTF-8')) <=> 0;
    }

    /** @return array<string, mixed>|list<array<string, mixed>>|null */
    public function toArray(): ?array
    {
        if (is_array($this->value)) {
            return array_map(static fn (RelatedRow $row): array => $row->toArray(), $this->value);
        }

        return $this->value?->toArray();
    }
}
