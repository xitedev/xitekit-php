<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

use RuntimeException;
use Xite\Xitekit\Core\Auth\McpLevel;

/**
 * The actor holds the tool's permission and the cap, but the token's level is too low: answer
 * `403` with `insufficient_scope` and this level's scope, so the agent can ask for more.
 */
final class StepUp extends RuntimeException
{
    public function __construct(public readonly McpLevel $level)
    {
        parent::__construct("insufficient_scope: {$level->scope()}");
    }
}
