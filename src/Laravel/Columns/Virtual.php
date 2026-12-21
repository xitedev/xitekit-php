<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Columns;

use Attribute;

/**
 * A hand-written case of a `xitekit:columns` enum (a computed or relation name, not a column):
 * `--force` keeps it and `--check` ignores it.
 */
#[Attribute(Attribute::TARGET_CLASS_CONSTANT)]
final readonly class Virtual {}
