<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use Stringable;

/** One key of an applied sort: `name` or `-name`. */
final readonly class SortKey implements Stringable
{
    public function __construct(public string $key, public bool $descending = false) {}

    /** @return list<self> */
    public static function parse(string $expression): array
    {
        return array_map(
            static fn (string $part): self => new self(str_starts_with($part, '-') ? substr($part, 1) : $part, str_starts_with($part, '-')),
            explode(',', $expression),
        );
    }

    public function __toString(): string
    {
        return ($this->descending ? '-' : '').$this->key;
    }
}
