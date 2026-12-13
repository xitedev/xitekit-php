<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use JsonSerializable;
use stdClass;

/** The applied search (`search.schema.json#/$defs/state`). */
final readonly class SearchState implements JsonSerializable
{
    /** @param array<string, string> $fields per-key terms by allowlisted key */
    public function __construct(public string $term = '', public array $fields = [], public bool $strict = false) {}

    /** @return array{term: string, fields: stdClass, strict: bool} */
    public function toArray(): array
    {
        $fields = $this->fields;
        ksort($fields, SORT_STRING);

        return ['term' => $this->term, 'fields' => (object) $fields, 'strict' => $this->strict];
    }

    /** @return array{term: string, fields: stdClass, strict: bool} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
