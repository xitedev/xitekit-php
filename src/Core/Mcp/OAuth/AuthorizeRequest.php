<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

use Xite\Xitekit\Core\Auth\McpLevel;

/** A checked authorization request, to be stored server-side for the consent page. */
final readonly class AuthorizeRequest
{
    public function __construct(
        public string $clientId,
        public string $redirectUri,
        public string $codeChallenge,
        public ?string $state,
        public string $resource,
        public McpLevel $requested,
    ) {}
}
