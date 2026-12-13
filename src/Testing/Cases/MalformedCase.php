<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use LogicException;

/**
 * A case file the runner cannot run as written (an undeclared or malformed placeholder, a step
 * shape the DSL forbids). It breaks the case instead of failing one of its steps.
 */
final class MalformedCase extends LogicException {}
