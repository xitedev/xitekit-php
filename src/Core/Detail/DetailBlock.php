<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Detail;

use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Gated;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Check;

/**
 * A block of a blocks-layout detail page (D77) other than a widget: fields, media, activity,
 * component or flow. Gate it with `can()` / `visibleIf()`; a block with nothing to show the
 * actor is left out.
 */
abstract class DetailBlock
{
    use Gated;

    protected ?string $title = null;

    protected ?string $description = null;

    private ?int $span = null;

    protected function __construct(public readonly string $id) {}

    public function description(string $description): static
    {
        $this->description = Check::plainText($description, "block `{$this->id}` description");

        return $this;
    }

    /** Columns of the page grid, 1 to 12 and at most the grid's `cols`. */
    public function span(int $span): static
    {
        $this->span = Check::between($span, 1, 12, "block `{$this->id}` span");

        return $this;
    }

    /**
     * Resolve the gates of this block and of what it holds for one actor.
     *
     * @internal use `Detail::authorize()`
     */
    public function authorize(Permissions $permissions): void
    {
        $this->gate()->authorize($permissions);
    }

    /**
     * The block as this actor gets it; null when it has nothing to show.
     *
     * @internal
     *
     * @return array<string, mixed>|null
     *
     * @throws InvalidArgumentException when the block breaks a rule
     */
    public function toWire(): ?array
    {
        $body = $this->body();
        if ($body === null) {
            return null;
        }

        return array_filter([
            'type' => $this->type(),
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'span' => $this->span,
            ...$body,
        ], static fn (mixed $value): bool => $value !== null);
    }

    public function __clone()
    {
        if ($this->gate !== null) {
            $this->gate = clone $this->gate;
        }
    }

    abstract protected function type(): string;

    /**
     * The members after `span`; null when the block has nothing to show.
     *
     * @return array<string, mixed>|null
     */
    abstract protected function body(): ?array;

    protected function setTitle(string $title): void
    {
        $this->title = Check::title($title, "block `{$this->id}` title");
    }
}
