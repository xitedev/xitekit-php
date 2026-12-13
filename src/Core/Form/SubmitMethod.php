<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

/** `submit.method` of a form. */
enum SubmitMethod: string
{
    case Post = 'post';

    case Put = 'put';
}
