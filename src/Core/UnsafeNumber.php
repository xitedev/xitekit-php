<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

use InvalidArgumentException;

/** A number that is not a safe JSON integer or a canonical decimal string. */
final class UnsafeNumber extends InvalidArgumentException
{
    public function __construct(public readonly string $number)
    {
        parent::__construct(
            "`{$number}` is not a safe JSON integer (|n| <= 2^53 - 1) or a canonical decimal string; "
            .'send fractions as decimal strings',
        );
    }
}
