<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Dashboard;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;

/**
 * A `stat` widget: one value in the page or loaded from a URL. Stats are hidden, never masked:
 * an actor who may not see the figure does not get the widget.
 */
final class StatWidget extends Widget
{
    private ?string $icon = null;

    private ?string $href = null;

    private ?int $refreshMs = null;

    private string $label;

    /** @internal use `Widget::stat()`, `statContent()` or `lazyStat()` */
    public function __construct(
        string $id,
        string $label,
        private ?StatContent $content,
        private readonly ?string $url,
        private readonly ?StatValueType $lazyType = null,
    ) {
        parent::__construct($id);
        self::oneSource($content, $url);
        $this->label = Check::title($label, "stat `{$id}` label");
    }

    /**
     * The change of a number stat in the page; a lazy stat's answer carries its own.
     *
     * @throws InvalidArgumentException
     */
    public function delta(StatDelta $delta): self
    {
        if ($this->content === null) {
            throw new InvalidArgumentException("stat `{$this->id}`: a lazy stat has no delta; its answer carries it");
        }
        $this->content = $this->content->delta($delta);

        return $this;
    }

    public function icon(string $icon): self
    {
        $this->icon = Check::icon($icon);

        return $this;
    }

    /** The card's same-origin link (D68); a `link` stat has none. */
    public function href(string $href): self
    {
        if ($this->valueType() === StatValueType::Link) {
            throw new InvalidArgumentException("stat `{$this->id}`: a link stat has no card href");
        }
        $this->href = Check::localHref($href);

        return $this;
    }

    /** Reload a lazy stat every `$ms` milliseconds while the page is visible (D110). */
    public function refreshMs(int $ms): self
    {
        if ($this->url === null) {
            throw new InvalidArgumentException("stat `{$this->id}`: refreshMs is only on a lazy stat (D110)");
        }
        $this->refreshMs = self::refresh($ms);

        return $this;
    }

    public function valueType(): ?StatValueType
    {
        return $this->content !== null ? $this->content->type : $this->lazyType;
    }

    protected function type(): string
    {
        return 'stat';
    }

    protected function body(): array
    {
        $source = $this->content !== null
            ? $this->content->toWire()
            : self::compact(['url' => $this->url, 'valueType' => $this->lazyType?->value]);

        return [
            'label' => $this->label,
            ...$source,
            ...self::compact(['refreshMs' => $this->refreshMs, 'icon' => $this->icon, 'href' => $this->href]),
        ];
    }
}
