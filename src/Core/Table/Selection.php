<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use JsonSerializable;
use Xite\Xitekit\Core\Number;

/** The selection as the client sees it (`selection.schema.json`, `meta.selection`). */
final readonly class Selection implements JsonSerializable
{
    /** @param array<string, mixed>|null $state the D66 locked-state token */
    public function __construct(public int $count, public bool $showSelected, public ?array $state = null) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $wire = ['count' => max(0, min($this->count, Number::MAX_SAFE_INTEGER)), 'showSelected' => $this->showSelected];
        if ($this->state !== null) {
            $wire['state'] = $this->state;
        }

        return $wire;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
