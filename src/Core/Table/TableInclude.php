<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use Xite\Xitekit\Core\Access\Gated;
use Xite\Xitekit\Core\Check;

/** A relation the client may ask for with `include=` (D120). */
final class TableInclude
{
    use Gated;

    /** Most includes offered to one actor (`includes` maxItems). */
    public const int MAX = 10;

    /** Most related rows of one parent in `included`. */
    public const int MAX_INCLUDED = 100;

    private function __construct(public readonly string $name) {}

    public static function of(string $name): self
    {
        return new self(Check::name($name, 'include'));
    }

    public function __clone()
    {
        if ($this->gate !== null) {
            $this->gate = clone $this->gate;
        }
    }
}
