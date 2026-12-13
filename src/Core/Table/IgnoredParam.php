<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;
use JsonSerializable;

/** One query parameter the server did not apply (`meta.ignored[]`). */
final readonly class IgnoredParam implements JsonSerializable
{
    public function __construct(public string $param, public IgnoreReason $reason, public ?string $value = null)
    {
        if ($param === '') {
            throw new InvalidArgumentException('an ignored parameter needs its query key');
        }
    }

    public function withReason(IgnoreReason $reason): self
    {
        return new self($this->param, $reason, $this->value);
    }

    /** @return array{param: string, value?: string, reason: string} */
    public function toArray(): array
    {
        $wire = ['param' => $this->param];
        if ($this->value !== null) {
            $wire['value'] = $this->value;
        }
        $wire['reason'] = $this->reason->value;

        return $wire;
    }

    /** @return array{param: string, value?: string, reason: string} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
