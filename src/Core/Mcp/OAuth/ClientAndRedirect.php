<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

/** The client id and the checked redirect URI of an authorization request, before the client is looked up. */
final readonly class ClientAndRedirect
{
    public function __construct(public string $clientId, public Redirect $redirect) {}
}
