<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

use LogicException;

/** A registry that cannot be built: a bad or duplicate name, a guard-named argument, or an account-security tool not allowed (D243 item 9). */
final class RegistryError extends LogicException {}
