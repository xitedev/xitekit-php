<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Detail;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;

/** An arrow between two nodes of a flow block (`$defs/flowEdge`). */
final class FlowEdge
{
    private ?string $label = null;

    private ?FlowState $state = null;

    private function __construct(public readonly string $from, public readonly string $to) {}

    /** @throws InvalidArgumentException */
    public static function make(string $from, string $to): self
    {
        if ($from === $to) {
            throw new InvalidArgumentException("a flow edge joins `{$from}` to itself");
        }

        return new self(Check::identifier($from, 'flow edge from'), Check::identifier($to, 'flow edge to'));
    }

    public function label(string $label): self
    {
        $this->label = Check::text($label, FlowBlock::MAX_LABEL, 'flow edge label');

        return $this;
    }

    public function state(FlowState $state): self
    {
        $this->state = $state;

        return $this;
    }

    /**
     * @internal
     *
     * @return array<string, string>
     */
    public function toWire(): array
    {
        return array_filter([
            'from' => $this->from,
            'to' => $this->to,
            'label' => $this->label,
            'state' => $this->state?->value,
        ], static fn (?string $value): bool => $value !== null);
    }
}
