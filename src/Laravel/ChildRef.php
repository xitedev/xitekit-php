<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

/** Which ref of an `async_select` field opened a child form (D73, D166). */
enum ChildRef: int
{
    /** `create`: the child creates a record; its calls carry no `key`. */
    case Create = 0;

    /** `edit`: the child edits the field's current value; its calls carry `key`. */
    case Edit = 1;
}
