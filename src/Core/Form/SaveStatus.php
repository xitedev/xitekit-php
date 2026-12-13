<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

/** `status` of a save answer. */
enum SaveStatus: string
{
    case Created = 'created';

    case Updated = 'updated';

    case Submitted = 'submitted';
}
