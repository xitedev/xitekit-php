<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;

/** Table paging (`table.schema.json#/$defs/pagination`): 1 to 500 rows a page. */
final readonly class Pagination
{
    /** @param list<int>|null $options */
    private function __construct(public int $perPage, public ?array $options, public ?PaginationMode $mode) {}

    /** @param list<int>|null $options the sizes the client may pick */
    public static function of(int $perPage, ?array $options = null, ?PaginationMode $mode = null): self
    {
        Check::between($perPage, 1, 500, 'perPage');
        if ($options !== null) {
            if ($options === []) {
                throw new InvalidArgumentException('perPageOptions is not empty');
            }
            foreach ($options as $option) {
                Check::between($option, 1, 500, 'perPageOptions entry');
            }
            if (count(array_unique($options)) !== count($options)) {
                throw new InvalidArgumentException('perPageOptions lists a size twice');
            }
        }

        return new self($perPage, $options, $mode);
    }

    /** Whether the client may ask for `$perPage` rows. */
    public function offers(int $perPage): bool
    {
        return $perPage >= 1 && $perPage <= 500 && ($perPage === $this->perPage || in_array($perPage, $this->options ?? [], true));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'perPage' => $this->perPage,
            'perPageOptions' => $this->options,
            'mode' => $this->mode?->value,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
