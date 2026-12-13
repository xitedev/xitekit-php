<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Palette;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;

/** One group of palette results (`paletteModule`, D79): at most 50 results with unique ids. */
final class PaletteModule
{
    public const int MAX_RESULTS = 50;

    private ?string $icon = null;

    /** @var list<PaletteResult> */
    private array $items = [];

    private bool $sendsCursor = false;

    private ?string $cursor = null;

    private function __construct(public readonly string $id, private readonly string $title) {}

    public static function make(string $id, string $title): self
    {
        return new self(Check::identifier($id, 'palette module id'), Check::title($title, 'palette module title'));
    }

    public function icon(string $icon): self
    {
        $this->icon = Check::icon($icon);

        return $this;
    }

    public function result(PaletteResult ...$results): self
    {
        foreach ($results as $result) {
            if (count($this->items) >= self::MAX_RESULTS) {
                throw new InvalidArgumentException("palette module `{$this->id}`: more than ".self::MAX_RESULTS.' results');
            }
            foreach ($this->items as $held) {
                if ($held->id === $result->id) {
                    throw new InvalidArgumentException("palette module `{$this->id}`: duplicate result id `{$result->id}`");
                }
            }
            $this->items[] = clone $result;
        }

        return $this;
    }

    /** The cursor of the next page (sealed by the adapter); null sends an explicit last page. */
    public function cursor(?string $cursor): self
    {
        if ($cursor !== null && ! PaletteRequest::isCursor($cursor)) {
            throw new InvalidArgumentException("palette module `{$this->id}`: malformed cursor");
        }
        $this->sendsCursor = true;
        $this->cursor = $cursor;

        return $this;
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $wire = ['id' => $this->id, 'title' => $this->title];
        if ($this->icon !== null) {
            $wire['icon'] = $this->icon;
        }
        $wire['items'] = array_map(static fn (PaletteResult $result): array => $result->toArray(), $this->items);
        if ($this->sendsCursor) {
            $wire['cursor'] = $this->cursor;
        }

        return $wire;
    }
}
