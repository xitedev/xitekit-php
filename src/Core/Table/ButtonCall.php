<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/**
 * The command a `POST {endpoint}/buttons/{key}` call runs (D39), from {@see Table::buttonCall()}:
 * a row command, whose row the handler reaches through the actor's scope, or a global one,
 * which never asks the scope.
 */
final readonly class ButtonCall
{
    private function __construct(public Command $command, public bool $forRow) {}

    public static function row(Command $command): self
    {
        return new self($command, true);
    }

    public static function global(Command $command): self
    {
        return new self($command, false);
    }
}
