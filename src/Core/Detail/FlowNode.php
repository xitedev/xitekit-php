<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Detail;

use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Gated;
use Xite\Xitekit\Core\Badge;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Text;
use Xite\Xitekit\Core\Validate;

/**
 * A step of a flow block (`$defs/flowNode`): a title, up to 4 badges and 8 values, and either a
 * same-origin link or a drawer of up to 50 rows. Gate it with `can()` / `visibleIf()`; edges to
 * a hidden node are left out with it.
 */
final class FlowNode
{
    use Gated;

    public const int MAX_TITLE = 120;

    public const int MAX_BADGES = 4;

    public const int MAX_VALUES = 8;

    public const int MAX_DRAWER_ROWS = 50;

    public const int MAX_TEXT = 500;

    private ?string $lane = null;

    private ?string $icon = null;

    /** @var list<Badge> */
    private array $badges = [];

    /** @var list<array{label: string, text: string}> */
    private array $values = [];

    private ?FlowState $state = null;

    private ?string $href = null;

    private ?string $drawerTitle = null;

    /** @var list<array{label: string, text: string}>|null */
    private ?array $drawer = null;

    private function __construct(public readonly string $id, public readonly string $title) {}

    /** @throws InvalidArgumentException */
    public static function make(string $id, string $title): self
    {
        return new self(Check::identifier($id, 'flow node id'), Check::text($title, self::MAX_TITLE, "flow node `{$id}` title"));
    }

    /** The lane the node sits in; a block with lanes puts every node in one. */
    public function lane(string $lane): self
    {
        $this->lane = Check::identifier($lane, "flow node `{$this->id}` lane");

        return $this;
    }

    public function laneId(): ?string
    {
        return $this->lane;
    }

    public function icon(string $icon): self
    {
        $this->icon = Check::icon($icon);

        return $this;
    }

    public function badge(Badge $badge): self
    {
        if (count($this->badges) >= self::MAX_BADGES) {
            throw new InvalidArgumentException("flow node `{$this->id}` has at most ".self::MAX_BADGES.' badges');
        }
        $this->badges[] = $badge;

        return $this;
    }

    public function value(string $label, string $text): self
    {
        if (count($this->values) >= self::MAX_VALUES) {
            throw new InvalidArgumentException("flow node `{$this->id}` has at most ".self::MAX_VALUES.' values');
        }
        $this->values[] = $this->row($label, $text);

        return $this;
    }

    public function state(FlowState $state): self
    {
        $this->state = $state;

        return $this;
    }

    /** A same-origin link; a node has a link or a drawer, not both. */
    public function href(string $href): self
    {
        if ($this->drawer !== null || $this->drawerTitle !== null) {
            throw new InvalidArgumentException("flow node `{$this->id}` has a drawer, so it takes no link");
        }
        $this->href = Check::localHref($href);

        return $this;
    }

    public function drawerTitle(string $title): self
    {
        $this->noLink();
        $this->drawerTitle = Check::text($title, self::MAX_TITLE, "flow node `{$this->id}` drawer title");

        return $this;
    }

    public function drawerRow(string $label, string $text): self
    {
        $this->noLink();
        if (count($this->drawer ?? []) >= self::MAX_DRAWER_ROWS) {
            throw new InvalidArgumentException("flow node `{$this->id}`: a drawer has at most ".self::MAX_DRAWER_ROWS.' rows');
        }
        $this->drawer[] = $this->row($label, $text);

        return $this;
    }

    /** @internal */
    public function drawerRows(): int
    {
        return count($this->drawer ?? []);
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException for a drawer title without rows
     */
    public function toWire(): array
    {
        if ($this->drawerTitle !== null && $this->drawer === null) {
            throw new InvalidArgumentException("flow node `{$this->id}`: a drawer has 1 to ".self::MAX_DRAWER_ROWS.' rows');
        }

        return array_filter([
            'id' => $this->id,
            'lane' => $this->lane,
            'title' => $this->title,
            'icon' => $this->icon,
            'badges' => $this->badges === [] ? null : array_map(static fn (Badge $badge): array => $badge->toArray(), $this->badges),
            'values' => $this->values === [] ? null : $this->values,
            'state' => $this->state?->value,
            'href' => $this->href,
            'drawer' => $this->drawer === null ? null : array_filter(['title' => $this->drawerTitle, 'rows' => $this->drawer], static fn (mixed $value): bool => $value !== null),
        ], static fn (mixed $value): bool => $value !== null);
    }

    public function __clone()
    {
        if ($this->gate !== null) {
            $this->gate = clone $this->gate;
        }
    }

    private function noLink(): void
    {
        if ($this->href !== null) {
            throw new InvalidArgumentException("flow node `{$this->id}` has a link, so it takes no drawer");
        }
    }

    /** @return array{label: string, text: string} */
    private function row(string $label, string $text): array
    {
        if (! Validate::plainText($text) || Text::length($text) > self::MAX_TEXT) {
            throw new InvalidArgumentException("flow node `{$this->id}` value text is at most ".self::MAX_TEXT.' characters of UTF-8 text');
        }

        return ['label' => Check::text($label, FlowBlock::MAX_LABEL, "flow node `{$this->id}` value label"), 'text' => $text];
    }
}
