<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use InvalidArgumentException;
use JsonSerializable;
use Xite\Xitekit\Core\Number;
use Xite\Xitekit\Core\SelectOption;
use Xite\Xitekit\Core\Text;

/** One page of an options call (`options.schema.json`): items, `hasMore` and the next cursor. */
final readonly class OptionsResponse implements JsonSerializable
{
    /** @param list<SelectOption> $items */
    private function __construct(public array $items, public bool $hasMore, public ?string $cursor) {}

    /**
     * A page with more after it.
     *
     * @param  iterable<SelectOption>  $items
     *
     * @throws InvalidArgumentException for a cursor of more than 512 characters or an unsafe value
     */
    public static function page(iterable $items, string $cursor): self
    {
        if ($cursor === '' || Text::length($cursor) > OptionsRequest::MAX_CURSOR || Text::hasControl($cursor)) {
            throw new InvalidArgumentException('options `cursor` has 1 to 512 characters without control characters');
        }

        return self::checked($items, true, $cursor);
    }

    /**
     * The last page.
     *
     * @param  iterable<SelectOption>  $items
     *
     * @throws InvalidArgumentException for an unsafe option value
     */
    public static function last(iterable $items): self
    {
        return self::checked($items, false, null);
    }

    /** @return array{items: list<array<string, mixed>>, hasMore: bool, cursor: string|null} */
    public function toArray(): array
    {
        return [
            'items' => array_map(static fn (SelectOption $option): array => $option->toArray(), $this->items),
            'hasMore' => $this->hasMore,
            'cursor' => $this->cursor,
        ];
    }

    /** @return array{items: list<array<string, mixed>>, hasMore: bool, cursor: string|null} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param iterable<SelectOption> $items */
    private static function checked(iterable $items, bool $hasMore, ?string $cursor): self
    {
        $list = [];
        foreach ($items as $item) {
            if (is_int($item->value) && ! Number::isSafe($item->value)) {
                throw new InvalidArgumentException("option value `{$item->value}` is not a safe integer");
            }
            $list[] = $item;
        }

        return new self($list, $hasMore, $cursor);
    }
}
