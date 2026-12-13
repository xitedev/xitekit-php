<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

use InvalidArgumentException;
use Xite\Xitekit\Core\Badge;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Validate;

/** An icon button of the app topbar (`$defs/topbarItem`): a same-origin link or a client event. */
final class TopbarItem
{
    private ?string $title = null;

    private ?Badge $badge = null;

    /** @param array{url: string}|array{event: string} $action */
    private function __construct(public readonly string $id, public readonly string $icon, private readonly array $action) {}

    /** @throws InvalidArgumentException */
    public static function link(string $id, string $icon, string $href): self
    {
        return new self(Check::identifier($id, 'topbar item id'), Check::icon($icon), ['url' => Check::localHref($href)]);
    }

    /** A named client event such as `palette.open` (`^[a-z][a-z0-9_.:-]*$`). */
    public static function clientEvent(string $id, string $icon, string $event): self
    {
        if (preg_match('/^[a-z][a-z0-9_.:-]*$/D', $event) !== 1) {
            throw new InvalidArgumentException("topbar item `{$id}`: `{$event}` is not a client event name");
        }

        return new self(Check::identifier($id, 'topbar item id'), Check::icon($icon), ['event' => $event]);
    }

    public function title(string $title): self
    {
        if (! Validate::plainText($title)) {
            throw new InvalidArgumentException("topbar item `{$this->id}` title is at most 4000 characters of UTF-8 text");
        }
        $this->title = $title;

        return $this;
    }

    public function badge(Badge $badge): self
    {
        $this->badge = $badge;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id,
            'icon' => $this->icon,
            'title' => $this->title,
            'badge' => $this->badge?->toArray(),
            'action' => $this->action,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
