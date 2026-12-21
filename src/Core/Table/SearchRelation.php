<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use BackedEnum;
use InvalidArgumentException;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Name;

/** Fields of a related resource searched through `path` (`search.schema.json#/$defs/relation`). */
final readonly class SearchRelation
{
    /** @param list<string> $fields */
    private function __construct(public string $path, public array $fields) {}

    public static function of(string $path, string|BackedEnum ...$fields): self
    {
        if ($fields === []) {
            throw new InvalidArgumentException("search relation `{$path}` names no field");
        }

        return new self(Check::path($path, 'search relation'), Check::uniqueNames(Name::all($fields), 'search relation field'));
    }

    /** @return list<string> the dotted keys `path.field` */
    public function keys(): array
    {
        return array_map(fn (string $field): string => "{$this->path}.{$field}", $this->fields);
    }
}
