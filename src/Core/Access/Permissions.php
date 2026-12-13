<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Access;

/**
 * Answers whether the current actor holds a permission code such as `admin.items.manage`.
 * Implement it for your user type, or wrap a closure or a list with `Permissions::of`.
 */
interface Permissions
{
    public function allows(string $permission): bool;
}
