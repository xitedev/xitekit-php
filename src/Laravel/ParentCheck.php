<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

/**
 * What {@see ParentHandles::resolve()} found: no `X-Xitekit-Parent` header (the child form
 * works standalone), a handle that resolves (with its {@see ParentContext}), or a refused one
 * (answer {@see ParentHandles::refuseLoad()} or {@see ParentHandles::refuseSave()} and change
 * nothing).
 */
final readonly class ParentCheck
{
    private function __construct(public ?ParentContext $context, private bool $sent) {}

    public static function absent(): self
    {
        return new self(null, false);
    }

    public static function resolved(ParentContext $context): self
    {
        return new self($context, true);
    }

    public static function refused(): self
    {
        return new self(null, true);
    }

    public function isAbsent(): bool
    {
        return ! $this->sent;
    }

    public function isRefused(): bool
    {
        return $this->sent && $this->context === null;
    }
}
