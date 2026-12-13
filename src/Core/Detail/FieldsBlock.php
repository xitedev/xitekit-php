<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Detail;

use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Check;

/** A section as a block (`$defs/fieldsBlock`): labelled items on 1 to 4 columns. */
final class FieldsBlock extends DetailBlock
{
    private DetailSection $section;

    /** @throws InvalidArgumentException */
    public static function make(string $id): self
    {
        $section = DetailSection::make(Check::identifier($id, 'fields block id'));
        $block = new self($id);
        $block->section = $section;

        return $block;
    }

    public function title(string $title): self
    {
        $this->setTitle($title);

        return $this;
    }

    /** Columns the items are laid on, 1 to 4. */
    public function columns(int $columns): self
    {
        $this->section->columns($columns);

        return $this;
    }

    public function item(DetailItem ...$items): self
    {
        $this->section->item(...$items);

        return $this;
    }

    /** @return list<DetailItem> */
    public function items(): array
    {
        return $this->section->items();
    }

    public function authorize(Permissions $permissions): void
    {
        parent::authorize($permissions);
        $this->section->authorize($permissions);
    }

    public function __clone()
    {
        parent::__clone();
        $this->section = clone $this->section;
    }

    protected function type(): string
    {
        return 'fields';
    }

    protected function body(): ?array
    {
        $section = $this->section->toWire();
        if ($section === null) {
            return null;
        }

        return ['columns' => $section['columns'] ?? null, 'items' => $section['items']];
    }
}
