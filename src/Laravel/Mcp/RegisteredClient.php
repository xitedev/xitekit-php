<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Xite\Xitekit\Core\Secret;

/** A pre-registered client just created, with the secret of a confidential one: show it once. */
final readonly class RegisteredClient
{
    /** @param Secret<string>|null $secret */
    public function __construct(public McpClient $client, public ?Secret $secret) {}

    public function __serialize(): never
    {
        throw new \LogicException('a registered client holds a show-once secret');
    }
}
