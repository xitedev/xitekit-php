<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Access;

use LogicException;

/** An entry gated with `can()` was serialized before `authorize()`. */
final class UnresolvedPermission extends LogicException
{
    public function __construct(public readonly string $permission)
    {
        parent::__construct("permission `{$permission}` was not resolved: call authorize(\$permissions) before serializing");
    }
}
