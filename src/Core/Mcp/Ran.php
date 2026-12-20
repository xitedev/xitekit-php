<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

/** A tool's answer, and whether it is the stored answer of an earlier call. */
final readonly class Ran
{
    public function __construct(public mixed $value, public bool $replayed = false) {}
}
