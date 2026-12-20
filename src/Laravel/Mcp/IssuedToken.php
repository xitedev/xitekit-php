<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Xite\Xitekit\Core\Mcp\TokenSecret;

/** A token just created or rotated, with its secret: show the secret once, in this answer only. */
final readonly class IssuedToken
{
    public function __construct(public StoredToken $token, public TokenSecret $secret) {}
}
