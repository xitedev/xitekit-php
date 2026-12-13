<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Detail;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Media;

/**
 * Files and images of the record (`$defs/mediaBlock`): 1 to 100 items with unique ids, left
 * out when there is none. URLs are the server's own (a signed or scoped URL, never a storage
 * URL the actor could not open otherwise).
 */
final class MediaBlock extends DetailBlock
{
    public const int MAX_ITEMS = 100;

    /** @var list<Media> */
    private array $items = [];

    /** @throws InvalidArgumentException */
    public static function make(string $id): self
    {
        return new self(Check::identifier($id, 'media block id'));
    }

    public function title(string $title): self
    {
        $this->setTitle($title);

        return $this;
    }

    public function item(Media ...$items): self
    {
        if (count($this->items) + count($items) > self::MAX_ITEMS) {
            throw new InvalidArgumentException("media block `{$this->id}` has at most ".self::MAX_ITEMS.' files');
        }
        array_push($this->items, ...$items);

        return $this;
    }

    protected function type(): string
    {
        return 'media';
    }

    protected function body(): ?array
    {
        if ($this->items === []) {
            return null;
        }

        return ['items' => array_map(static fn (Media $media): array => $media->toArray(), $this->items)];
    }
}
