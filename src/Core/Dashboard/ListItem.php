<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Dashboard;

use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Gated;
use Xite\Xitekit\Core\Check;

/**
 * One row of a list widget (D119): a label, an optional second line, value (under the stat
 * value rules, without a delta), icon and same-origin link. A row gated with `can()` /
 * `visibleIf()` is left out for an actor who may not see it. Do not add a row whose value the
 * actor would only see masked: list rows are never sent masked.
 */
final class ListItem
{
    use Gated;

    public const int MAX_LABEL = 200;

    public const int MAX_DESCRIPTION = 500;

    private ?string $description = null;

    private ?StatContent $value = null;

    private ?string $icon = null;

    private ?string $href = null;

    private function __construct(public readonly string $label) {}

    /** @throws InvalidArgumentException */
    public static function make(string $label): self
    {
        return new self(Check::text($label, self::MAX_LABEL, 'a list row label'));
    }

    public function description(string $description): self
    {
        $this->description = Check::text($description, self::MAX_DESCRIPTION, 'a list row description');

        return $this;
    }

    /** @throws InvalidArgumentException for a value with a delta, or a link value on a linked row */
    public function value(StatContent $value): self
    {
        if ($value->delta !== null) {
            throw new InvalidArgumentException('a list row value has no delta');
        }
        if ($this->href !== null && $value->type === StatValueType::Link) {
            throw new InvalidArgumentException('a list row with a link value has no href');
        }
        $this->value = $value;

        return $this;
    }

    public function icon(string $icon): self
    {
        $this->icon = Check::icon($icon);

        return $this;
    }

    /** @throws InvalidArgumentException */
    public function href(string $href): self
    {
        if ($this->value?->type === StatValueType::Link) {
            throw new InvalidArgumentException('a list row with a link value has no href');
        }
        $this->href = Check::localHref($href);

        return $this;
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     */
    public function toWire(): array
    {
        return [
            'label' => $this->label,
            ...array_filter(['description' => $this->description], static fn (?string $value): bool => $value !== null),
            ...($this->value?->toWire() ?? []),
            ...array_filter(['icon' => $this->icon, 'href' => $this->href], static fn (?string $value): bool => $value !== null),
        ];
    }

    public function __clone()
    {
        if ($this->gate !== null) {
            $this->gate = clone $this->gate;
        }
    }
}
