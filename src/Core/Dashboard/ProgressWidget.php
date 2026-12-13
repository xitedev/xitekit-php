<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Dashboard;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;

/**
 * A `progress` widget (D119): one bar from 0 to `max`, in the page or loaded from a URL. The
 * renderer exposes it as a progressbar and never by color alone.
 */
final class ProgressWidget extends Widget
{
    private string $label;

    private ?string $icon = null;

    private ?string $href = null;

    private ?int $refreshMs = null;

    /** @internal use `Widget::progress()` or `lazyProgress()` */
    public function __construct(string $id, string $label, private ?ProgressReading $reading, private readonly ?string $url)
    {
        parent::__construct($id);
        self::oneSource($reading, $url);
        $this->label = Check::text($label, ListItem::MAX_LABEL, "progress `{$id}` label");
    }

    /** The shown reading ("3 of 5 steps"); a lazy bar's answer carries its own. */
    public function valueText(string $text): self
    {
        $this->reading = $this->embedded('valueText')->valueText($text);

        return $this;
    }

    /** The bar's tone; a lazy bar's answer carries its own. */
    public function tone(Tone $tone): self
    {
        $this->reading = $this->embedded('tone')->tone($tone);

        return $this;
    }

    public function icon(string $icon): self
    {
        $this->icon = Check::icon($icon);

        return $this;
    }

    public function href(string $href): self
    {
        $this->href = Check::localHref($href);

        return $this;
    }

    /** Reload a lazy bar every `$ms` milliseconds while the page is visible (D110). */
    public function refreshMs(int $ms): self
    {
        if ($this->url === null) {
            throw new InvalidArgumentException("progress `{$this->id}`: refreshMs is only on a lazy bar (D110)");
        }
        $this->refreshMs = self::refresh($ms);

        return $this;
    }

    protected function type(): string
    {
        return 'progress';
    }

    protected function body(): array
    {
        return [
            'label' => $this->label,
            ...self::compact(['icon' => $this->icon, 'href' => $this->href]),
            ...($this->reading?->toWire() ?? []),
            ...self::compact(['url' => $this->url, 'refreshMs' => $this->refreshMs]),
        ];
    }

    private function embedded(string $what): ProgressReading
    {
        return $this->reading ?? throw new InvalidArgumentException("progress `{$this->id}`: {$what} is for a bar in the page; a lazy answer carries it");
    }
}
