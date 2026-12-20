<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

use RuntimeException;

/** A refusal after the redirect URI is trusted: redirect it with {@see Authorize::errorRedirect()}. */
final class AuthorizeError extends RuntimeException
{
    public function __construct(public readonly OAuthError $error, public readonly ?string $state)
    {
        parent::__construct($error->getMessage());
    }
}
