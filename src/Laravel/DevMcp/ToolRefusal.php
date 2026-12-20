<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\DevMcp;

/** A call the server refuses: its message is fixed text, never a value or an exception's. */
final class ToolRefusal extends \RuntimeException {}
