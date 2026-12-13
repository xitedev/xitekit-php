<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use UnexpectedValueException;

/** An applied filter value that is not a case of the enum asked for. */
final class UnknownChoice extends UnexpectedValueException
{
    public function __construct(public readonly string $filter)
    {
        parent::__construct("filter `{$filter}`: the applied value is not a case of its enum");
    }
}
