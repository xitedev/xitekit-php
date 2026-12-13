<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Core\Key;

/** One item of a many relation cell (`cell.items[]`): a label, optionally its key, link and color. */
final readonly class CellItem
{
    private function __construct(public string $label, public ?Key $id, public ?string $href, public ?string $color) {}

    public static function of(string $label, int|string|null $id = null, ?string $href = null, ?string $color = null): self
    {
        if ($href !== null && ! Href::isHref($href)) {
            throw new InvalidArgumentException('cell item href is not a safe link');
        }

        return new self(Check::plainText($label, 'cell item label'), $id === null ? null : Key::of($id), $href, $color === null ? null : Check::color($color));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'label' => $this->label,
            'id' => $this->id?->value,
            'href' => $this->href,
            'color' => $this->color,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
