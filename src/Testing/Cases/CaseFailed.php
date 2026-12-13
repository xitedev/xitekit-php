<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use RuntimeException;

/** A case whose answers differ from its expected files; the message is the case report. */
final class CaseFailed extends RuntimeException {}
