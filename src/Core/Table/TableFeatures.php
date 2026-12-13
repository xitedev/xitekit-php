<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/**
 * The opt-in controls of a table widget (`dashboard.schema.json#/$defs/tableFeatures`); every
 * flag is off unless set, and no features means all off.
 */
final readonly class TableFeatures
{
    public function __construct(
        public bool $pagination = false,
        public bool $sort = false,
        public bool $filters = false,
        public bool $search = false,
        public bool $selection = false,
        public bool $reorder = false,
        public bool $history = false,
    ) {}

    /** @return array<string, true> */
    public function toArray(): array
    {
        $on = [];
        foreach (get_object_vars($this) as $name => $flag) {
            if ($flag === true) {
                $on[(string) $name] = true;
            }
        }

        return $on;
    }
}
