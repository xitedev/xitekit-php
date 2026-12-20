<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

use Closure;
use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Auth\McpMaxLevel;

/** Who calls and what they hold now: the principal, the token's level, the actor's cap and permissions, and the guards. */
final readonly class Caller
{
    /** @var Closure(string): bool */
    private Closure $permitted;

    /** @param callable(string): bool $permitted whether the actor holds a permission now */
    public function __construct(
        public Principal $principal,
        public McpLevel $token,
        public McpMaxLevel $cap,
        callable $permitted,
        public Guards $guards,
    ) {
        $this->permitted = $permitted(...);
    }

    public function permits(string $permission): bool
    {
        return ($this->permitted)($permission) === true;
    }

    /** Whether the tool is permitted and within the cap: above the cap a tool narrows away, since no consent could grant more. */
    public function reaches(Tool $tool): bool
    {
        return ($tool->permission === null || $this->permits($tool->permission)) && $this->cap->allows($tool->kind->level());
    }
}
