<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Detail;

use BackedEnum;
use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Gated;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Name;
use Xite\Xitekit\Core\SecretName;
use Xite\Xitekit\Core\Table\Cell;

/**
 * One labelled value of a detail page (`detail.schema.json#/$defs/item`): in `meta`, a section
 * or a fields block. The value is a table cell (D54). Gate it with `can()` / `visibleIf()`; an
 * item whose name looks like a secret (`api_key`, `password`) is refused unless its value is
 * masked or null, or the name is cleared with `notSecret()`.
 */
final class DetailItem
{
    use Gated;

    /** Most columns an item spans in its section. */
    public const int MAX_SPAN = 4;

    private ?int $span = null;

    private bool $notSecret = false;

    private function __construct(public readonly string $name, public readonly string $label, public readonly Cell $value) {}

    /** @throws InvalidArgumentException */
    public static function make(string|BackedEnum $name, string $label, Cell $value): self
    {
        $name = Name::of($name);

        return new self(Check::name($name, 'item name'), Check::title($label, "item `{$name}` label"), $value);
    }

    /** Columns of the section the item covers, 1 to 4 and at most the section's `columns`. */
    public function span(int $span): self
    {
        $this->span = Check::between($span, 1, self::MAX_SPAN, "item `{$this->name}` span");

        return $this;
    }

    /** The name only looks like a secret: send the value as it is. */
    public function notSecret(): self
    {
        $this->notSecret = true;

        return $this;
    }

    public function isSecretName(): bool
    {
        return ! $this->notSecret && SecretName::looks($this->name);
    }

    public function hasSpan(): bool
    {
        return $this->span !== null;
    }

    /**
     * The item as the client gets it.
     *
     * @internal
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException when the item breaks a rule
     */
    public function toWire(): array
    {
        $problem = $this->value->problem();
        if ($problem !== null) {
            throw new InvalidArgumentException("item `{$this->name}`: {$problem}");
        }
        $value = $this->value->toArray();
        if ($value === []) {
            throw new InvalidArgumentException("item `{$this->name}` has an empty cell; send `Cell::null()` for no value");
        }
        if ($this->isSecretName() && ! $this->value->isMasked() && ! $this->value->isNull()) {
            throw new InvalidArgumentException(SecretName::refused('detail item', $this->name));
        }

        return array_filter([
            'name' => $this->name,
            'label' => $this->label,
            'value' => $value,
            'span' => $this->span,
        ], static fn (mixed $value): bool => $value !== null);
    }

    public function __clone()
    {
        if ($this->gate !== null) {
            $this->gate = clone $this->gate;
        }
    }
}
