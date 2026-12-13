<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

use LogicException;

/**
 * A payload the builders refuse to send: it breaks a rule of the spec or a secure default
 * (a secret name, a masked column used as a sort key). Raised when the payload is serialized.
 */
final class InvalidPayload extends LogicException {}
