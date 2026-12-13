<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;

/** A widget's pinned sort that the table does not allow for this actor. */
final class InvalidSort extends InvalidArgumentException
{
    public function __construct(public readonly string $sort)
    {
        parent::__construct('sort `'.addcslashes($sort, "\0..\37\\").'` is not a sort the table allows');
    }
}
