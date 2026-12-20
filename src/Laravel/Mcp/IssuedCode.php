<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Xite\Xitekit\Core\Secret;

/** A grant just approved and its authorization code: put the code in the redirect, never in a log. */
final readonly class IssuedCode
{
    /** @param Secret<string> $code */
    public function __construct(public int $grantId, public Secret $code) {}

    public function __serialize(): never
    {
        throw new \LogicException('an issued code holds a secret');
    }
}
