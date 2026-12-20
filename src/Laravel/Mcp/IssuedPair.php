<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Xite\Xitekit\Core\Mcp\TokenSecret;

/** An access token and a refresh token just issued for a grant. */
final readonly class IssuedPair
{
    public function __construct(public TokenSecret $access, public TokenSecret $refresh) {}

    public function __serialize(): never
    {
        throw new \LogicException('an issued pair holds secrets');
    }
}
