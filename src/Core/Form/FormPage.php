<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use InvalidArgumentException;
use Xite\Xitekit\Core\Breadcrumb;
use Xite\Xitekit\Core\Check;

/** Page options of a `mode: page` form (`form.schema.json#/$defs/page`). */
final class FormPage
{
    private ?string $redirectAfterSave = null;

    /** @var list<Breadcrumb>|null */
    private ?array $breadcrumbs = null;

    /** false: not set; null: `back: null` (no back link) */
    private string|false|null $back = false;

    private ?bool $confirmDirtyLeave = null;

    public static function make(): self
    {
        return new self;
    }

    public function redirectAfterSave(string $href): self
    {
        $this->redirectAfterSave = Check::localHref($href);

        return $this;
    }

    /** @param array<mixed> $breadcrumbs Breadcrumb values */
    public function breadcrumbs(array $breadcrumbs): self
    {
        $this->breadcrumbs = array_map(
            static fn (mixed $crumb): Breadcrumb => $crumb instanceof Breadcrumb ? $crumb : throw new InvalidArgumentException('breadcrumbs are Breadcrumb values'),
            array_values($breadcrumbs),
        );

        return $this;
    }

    /** The back link; `null` sends `back: null` (no back link). */
    public function back(?string $href): self
    {
        $this->back = $href === null ? null : Check::localHref($href);

        return $this;
    }

    public function confirmDirtyLeave(bool $confirm = true): self
    {
        $this->confirmDirtyLeave = $confirm;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $wire = array_filter([
            'redirectAfterSave' => $this->redirectAfterSave,
            'breadcrumbs' => $this->breadcrumbs === null ? null : array_map(static fn (Breadcrumb $crumb): array => $crumb->toArray(), $this->breadcrumbs),
        ], static fn (mixed $value): bool => $value !== null);
        if ($this->back !== false) {
            $wire['back'] = $this->back === null ? null : ['href' => $this->back];
        }
        if ($this->confirmDirtyLeave !== null) {
            $wire['confirmDirtyLeave'] = $this->confirmDirtyLeave;
        }

        return $wire;
    }
}
