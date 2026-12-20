<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp;

/** Whether a write tool writes or only answers what it would write. */
enum Mode
{
    /** Answer `{before, after, blockers, warnings}`; write nothing. */
    case DryRun;
    /** Write. */
    case Apply;
}
