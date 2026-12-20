<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use RuntimeException;

/**
 * A unique key of the MCP tables was taken by a concurrent write: the caller settles it. Carries
 * no SQL, bindings or driver message (MySQL quotes the duplicate value).
 */
final class McpRace extends RuntimeException {}
