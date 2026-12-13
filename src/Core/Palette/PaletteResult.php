<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Palette;

use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\ClientAction;

/**
 * One palette result (`paletteResult`, D79). Build `title` and `subtitle` only from values the
 * actor sees unmasked; the target page re-authorizes the `url`.
 */
final class PaletteResult
{
    private ?string $subtitle = null;

    private ?string $icon = null;

    private function __construct(public readonly string $id, private readonly string $title, private readonly ClientAction $action) {}

    public static function make(string $id, string $title, ClientAction $action): self
    {
        return new self(Check::identifier($id, 'palette result id'), Check::title($title, 'palette result title'), $action);
    }

    /** A result that opens a same-origin page. */
    public static function link(string $id, string $title, string $href): self
    {
        return self::make($id, $title, ClientAction::to($href));
    }

    public function subtitle(string $subtitle): self
    {
        $this->subtitle = Check::plainText($subtitle, 'palette result subtitle');

        return $this;
    }

    public function icon(string $icon): self
    {
        $this->icon = Check::icon($icon);

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id,
            'title' => $this->title,
            'subtitle' => $this->subtitle,
            'icon' => $this->icon,
            'action' => $this->action->toArray(),
        ], static fn (mixed $value): bool => $value !== null);
    }
}
