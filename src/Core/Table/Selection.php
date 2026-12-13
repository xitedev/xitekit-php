<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use JsonSerializable;
use Xite\Xitekit\Core\Number;

/** The selection as the client sees it (`selection.schema.json`, `meta.selection`). */
final readonly class Selection implements JsonSerializable
{
    public function __construct(public int $count, public bool $showSelected) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        // The D66 `state` token comes with bulk runs (a later task).
        return ['count' => max(0, min($this->count, Number::MAX_SAFE_INTEGER)), 'showSelected' => $this->showSelected];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
