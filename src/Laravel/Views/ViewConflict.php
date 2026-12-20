<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Views;

/** Why a store refused a write: a name the owner already uses on the table, or one view over `max`. */
enum ViewConflict
{
    case NameTaken;
    case Limit;
}
