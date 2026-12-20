<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

/** What the server says about itself in `initialize`. */
final readonly class McpInfo
{
    /** @param ?string $instructions for the agent: where to start, how ids and links work */
    public function __construct(public string $name, public string $version, public ?string $instructions = null) {}
}
