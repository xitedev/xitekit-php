<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

/** One breadcrumb (`common.schema.json#/$defs/breadcrumb`). */
final readonly class Breadcrumb
{
    private function __construct(public string $title, public ?string $href) {}

    public static function of(string $title, ?string $href = null): self
    {
        return new self(Check::plainText($title, 'breadcrumb title'), $href === null ? null : Check::localHref($href));
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return $this->href === null ? ['title' => $this->title] : ['href' => $this->href, 'title' => $this->title];
    }
}
