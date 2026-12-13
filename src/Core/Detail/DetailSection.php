<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Detail;

use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Check;

/**
 * A titled group of items on a sections-layout detail page (`$defs/section`, D54), or the body
 * of a fields block. A section of which the actor may see no item is left out.
 */
final class DetailSection
{
    /** Most columns a section lays its items on. */
    public const int MAX_COLUMNS = 4;

    private ?string $title = null;

    private ?string $description = null;

    private ?int $columns = null;

    /** @var list<DetailItem> */
    private array $items = [];

    private function __construct(public readonly string $id) {}

    /** @throws InvalidArgumentException */
    public static function make(string $id): self
    {
        return new self(Check::identifier($id, 'section id'));
    }

    public function title(string $title): self
    {
        $this->title = Check::title($title, "section `{$this->id}` title");

        return $this;
    }

    public function description(string $description): self
    {
        $this->description = Check::plainText($description, "section `{$this->id}` description");

        return $this;
    }

    /** Columns the items are laid on, 1 to 4. */
    public function columns(int $columns): self
    {
        $this->columns = Check::between($columns, 1, self::MAX_COLUMNS, "section `{$this->id}` columns");

        return $this;
    }

    public function item(DetailItem ...$items): self
    {
        array_push($this->items, ...array_map(static fn (DetailItem $item): DetailItem => clone $item, array_values($items)));

        return $this;
    }

    /** @return list<DetailItem> */
    public function items(): array
    {
        return $this->items;
    }

    /** @internal */
    public function authorize(Permissions $permissions): void
    {
        foreach ($this->items as $item) {
            $item->gate()->authorize($permissions);
        }
    }

    /**
     * The section as this actor gets it, with the members after `type` of a fields block; null
     * when the actor may see no item.
     *
     * @internal
     *
     * @return array<string, mixed>|null
     *
     * @throws InvalidArgumentException when an item breaks a rule
     */
    public function toWire(): ?array
    {
        $items = [];
        foreach ($this->items as $item) {
            if ($item->gate()->check()) {
                $items[] = $item->toWire();
            }
        }
        if ($items === []) {
            return null;
        }

        return array_filter([
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'columns' => $this->columns,
            'items' => $items,
        ], static fn (mixed $value): bool => $value !== null);
    }

    public function __clone()
    {
        $this->items = array_map(static fn (DetailItem $item): DetailItem => clone $item, $this->items);
    }
}
