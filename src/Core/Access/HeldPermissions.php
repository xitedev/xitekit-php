<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Access;

use Closure;

/** `Permissions` from a closure or a list of held codes. */
final readonly class HeldPermissions implements Permissions
{
    /** @param Closure(string): bool $allows */
    private function __construct(private Closure $allows) {}

    /** @param Permissions|Closure(string): bool|iterable<string> $permissions */
    public static function of(Permissions|Closure|iterable $permissions): Permissions
    {
        if ($permissions instanceof Permissions) {
            return $permissions;
        }
        if ($permissions instanceof Closure) {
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
