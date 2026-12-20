<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** The answer of a view save or update (`table.schema.json#/$defs/viewSaveResponse`). */
final readonly class ViewSaveResponse
{
    /** @param list<IgnoredParam> $ignored the pairs the save dropped, in the order sent */
    public function __construct(public TableView $view, public array $ignored = []) {}

    /** @return array{view: array<string, mixed>, meta?: array{ignored: list<array<string, string>>}} */
    public function toArray(): array
    {
        $wire = ['view' => $this->view->toArray()];
        if ($this->ignored !== []) {
            $wire['meta'] = ['ignored' => array_map(static fn (IgnoredParam $ignored): array => $ignored->toArray(), $this->ignored)];
        }

        return $wire;
    }
}
