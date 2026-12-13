<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Access;

use Closure;

/** `Permissions` from a closure or a list of held codes. */
final readonly class HeldPermissions implements Permissions
{
    /** @param Closure(string): bool $allows */
    private function __construct(private Closure $allows) {}

    /** @param Permissions|callable(string): bool|iterable<string> $permissions */
    public static function of(Permissions|callable|iterable $permissions): Permissions
    {
        if ($permissions instanceof Permissions) {
            return $permissions;
        }
        if (is_callable($permissions)) {
            return new self(static fn (string $code): bool => $permissions($code) === true);
        }
        $held = [];
        foreach ($permissions as $code) {
            $held[$code] = true;
        }

        return new self(static fn (string $code): bool => isset($held[$code]));
    }

    public function allows(string $permission): bool
    {
        return ($this->allows)($permission);
    }
}
