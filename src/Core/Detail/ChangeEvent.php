<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Detail;

/** The event of a change-log entry (D249). */
enum ChangeEvent: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Deleted = 'deleted';
}
